#!/usr/bin/env python3

import argparse
import hashlib
import json
import re
import subprocess
import sys
from io import BytesIO
from pathlib import Path
from tempfile import TemporaryDirectory
from zipfile import ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parent.parent
SLUG = "htl-shop-tools"
PLUGIN = ROOT / SLUG
ENTRY_POINT = f"{SLUG}.php"
UPDATE_URI = "https://updates.th-lod.org/htl-shop-tools/"
MAX_PACKAGE_BYTES = 20 * 1024 * 1024
VERSION = r"(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)"
MINIMUM = r"[0-9]+\.[0-9]+(?:\.[0-9]+)?"
VERSION_CONSTANT = "define( 'HTL_SHOP_TOOLS_VERSION', '{}' );"
DEVELOPMENT_DIRS = {"dev", "node_modules", "tests", "test", "fixtures", "scripts"}
RUNTIME_SUFFIXES = {".php", ".js", ".css", ".png"}
LICENSE = "modules/cheetah/vendor/pdf-lib-LICENSE.md"


def header(source, name, pattern):
    match = re.search(rf"^\s*\* {re.escape(name)}: ({pattern})\s*$", source, re.M)
    if match is None or (name != "Update URI" and len(match[1]) > 24):
        raise ValueError(f"Missing or invalid plugin header: {name}")
    return match[1]


def version_number(version):
    if not isinstance(version, str) or len(version) > 24 or not re.fullmatch(VERSION, version):
        raise ValueError("Invalid release version.")
    return tuple(map(int, version.split(".")))


def package_name(version):
    return f"{SLUG}-{version}.zip"


def digest(data):
    return hashlib.sha256(data).hexdigest()


def read_plugin():
    files = {}
    for path in sorted(PLUGIN.rglob("*")):
        relative = path.relative_to(PLUGIN)
        if any(part.startswith(".") or part.lower() in DEVELOPMENT_DIRS for part in relative.parts):
            continue
        if path.is_symlink():
            raise ValueError(f"Unexpected symlink in plugin: {relative}")
        if path.is_file() and (path.suffix in RUNTIME_SUFFIXES or relative.as_posix() == LICENSE):
            files[relative.as_posix()] = path.read_bytes()
    return files


def build_release(files, version, output):
    source = files[ENTRY_POINT].decode("utf-8")
    source_version = header(source, "Version", VERSION)
    original_constant = VERSION_CONSTANT.format(source_version)
    if source.count(original_constant) != 1:
        raise ValueError("The plugin header and HTL_SHOP_TOOLS_VERSION must match.")
    header(source, "Update URI", re.escape(UPDATE_URI))
    entry_point = re.sub(
        rf"^(\s*\* Version: ){re.escape(source_version)}(?=\s*$)",
        rf"\g<1>{version}", source, count=1, flags=re.M,
    ).replace(original_constant, VERSION_CONSTANT.format(version), 1)
    manifest = {
        "version": version,
        "package": UPDATE_URI + package_name(version),
        "requires": header(source, "Requires at least", MINIMUM),
        "requires_php": header(source, "Requires PHP", MINIMUM),
    }

    buffer = BytesIO()
    # Stored entries keep release bytes identical across local and CI platforms.
    with ZipFile(buffer, "w") as archive:
        for name, contents in files.items():
            entry = ZipInfo(f"{SLUG}/{name}")
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, entry_point.encode("utf-8") if name == ENTRY_POINT else contents)

    package = buffer.getvalue()
    if len(package) >= MAX_PACKAGE_BYTES:
        raise ValueError("The ZIP exceeds the updater's download limit.")
    manifest["sha256"] = digest(package)
    manifest_bytes = (json.dumps(manifest, indent=2) + "\n").encode("utf-8")
    output.mkdir(parents=True, exist_ok=True)
    target = output / package_name(version)
    manifest_file = output / "manifest.json"
    if manifest_file.exists():
        previous = json.loads(manifest_file.read_bytes())
        if version_number(previous["version"]) > version_number(version):
            raise ValueError("Refusing to replace the manifest of a newer version.")
        if previous["version"] == version and previous != manifest:
            raise ValueError("The manifest for this version already has different contents.")

    with TemporaryDirectory(dir=output) as staging:
        temporary = Path(staging)
        archive_file = temporary / target.name
        archive_file.write_bytes(package)
        try:
            target.hardlink_to(archive_file)
        except FileExistsError:
            if target.read_bytes() != package:
                raise ValueError(f"{target.name} already has different contents. Bump the plugin version.")
        descriptor = temporary / manifest_file.name
        descriptor.write_bytes(manifest_bytes)
        descriptor.replace(manifest_file)
    return manifest_file


def release_floor(directory):
    return max(
        (version_number(path.stem[len(SLUG) + 1:]) for path in directory.glob(f"{SLUG}-*.zip")),
        default=(0, 0, 0),
    )


def is_ancestor(ancestor, descendant):
    result = subprocess.run(
        ["git", "merge-base", "--is-ancestor", ancestor, descendant], cwd=ROOT, check=False,
    )
    if result.returncode not in (0, 1):
        result.check_returncode()
    return result.returncode == 0


def prepare_release(files, source_version, published):
    """Prepare or reuse a release in the checked-out published branch."""
    commit = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    fingerprint = digest(json.dumps({name: digest(data) for name, data in files.items()}, sort_keys=True).encode())
    output = published / "pages" / SLUG
    manifest_file = output / "manifest.json"
    state_file = published / "release-state" / f"{SLUG}.json"
    legacy_version = json.loads((published / "manifest.json").read_bytes())["version"]
    legacy_floor = max(version_number(legacy_version), release_floor(published))
    if state_file.exists():
        state = json.loads(state_file.read_bytes())
        previous_commit = state["commit"]
        if not re.fullmatch(r"[0-9a-f]{40}", previous_commit):
            raise ValueError("Invalid source commit in the release record.")
        if previous_commit != commit and is_ancestor(commit, previous_commit):
            print("Skipping a source commit older than the last prepared release.", file=sys.stderr)
            return None
        if not is_ancestor(previous_commit, commit):
            raise ValueError("The source commit does not descend from the recorded release.")
        previous = json.loads(manifest_file.read_bytes())
        previous_version = version_number(previous["version"])
        package = output / package_name(previous["version"])
        if (previous_version != release_floor(output) or previous_version <= legacy_floor
                or previous["package"] != UPDATE_URI + package.name
                or digest(package.read_bytes()) != previous["sha256"]):
            raise ValueError("The saved Pages release is inconsistent with its archive or version history.")
        if state["fingerprint"] != fingerprint and previous_commit == commit:
            raise ValueError("The source files changed at the recorded commit.")
        reuse = state["fingerprint"] == fingerprint
        floor = previous_version
    else:
        if output.exists():
            raise ValueError("The Pages release directory exists without a release record.")
        reuse = False
        floor = legacy_floor

    if not reuse:
        latest = max(version_number(source_version), (floor[0], floor[1], floor[2] + 1))
        version = ".".join(map(str, latest))
        version_number(version)
        manifest_file = build_release(files, version, output)
    state_file.parent.mkdir(parents=True, exist_ok=True)
    state_file.write_text(json.dumps({"commit": commit, "fingerprint": fingerprint}, indent=2) + "\n", encoding="utf-8")
    return manifest_file


def main():
    parser = argparse.ArgumentParser(description="Build the plugin ZIP and update manifest.")
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--output", type=Path, help="Build at the plugin header version into this directory.")
    mode.add_argument("--published", type=Path, help="Prepare the next release in a published branch worktree.")
    args = parser.parse_args()
    try:
        files = read_plugin()
        version = header(files[ENTRY_POINT].decode("utf-8"), "Version", VERSION)
        if args.published is not None:
            manifest = prepare_release(files, version, args.published.resolve())
        else:
            output = args.output or ROOT / "outputs" / "pages-migration" / SLUG
            manifest = build_release(files, version, output.resolve())
    except (ValueError, OSError, KeyError, TypeError, subprocess.CalledProcessError) as error:
        parser.exit(1, f"Release failed: {error}\n")
    if manifest is not None:
        print(manifest)


if __name__ == "__main__":
    main()
