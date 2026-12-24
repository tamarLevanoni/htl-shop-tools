#!/usr/bin/env python3

import argparse
import hashlib
import json
import re
from pathlib import Path
from tempfile import TemporaryDirectory
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parent.parent
SLUG = "htl-shop-tools"
PLUGIN = ROOT / SLUG
UPDATE_URI = "https://th-lod.org/plugin-updates/htl-shop-tools/"


def header(source, name, pattern):
    match = re.search(rf"^\s*\* {re.escape(name)}: ({pattern})\s*$", source, re.M)
    if match is None:
        raise SystemExit(f"Missing or invalid plugin header: {name}")
    return match[1]


def main():
    parser = argparse.ArgumentParser(description="Build the plugin ZIP and update manifest.")
    parser.add_argument("--output", type=Path, default=ROOT / "outputs/plugin-updates" / SLUG)
    output = parser.parse_args().output.resolve()
    source = (PLUGIN / f"{SLUG}.php").read_text(encoding="utf-8")
    version = header(source, "Version", r"[0-9]+\.[0-9]+\.[0-9]+")
    if f"define( 'HTL_SHOP_TOOLS_VERSION', '{version}' );" not in source:
        raise SystemExit("The plugin header and HTL_SHOP_TOOLS_VERSION must match.")
    header(source, "Update URI", re.escape(UPDATE_URI))
    minimum = r"[0-9]+\.[0-9]+(?:\.[0-9]+)?"
    filename = f"{SLUG}-{version}.zip"
    manifest = {
        "version": version,
        "package": UPDATE_URI + filename,
        "requires": header(source, "Requires at least", minimum),
        "requires_php": header(source, "Requires PHP", minimum),
    }

    output.mkdir(parents=True, exist_ok=True)
    with TemporaryDirectory(dir=output) as staging:
        archive_path = Path(staging) / filename
        with ZipFile(archive_path, "w") as archive:
            for path in sorted(PLUGIN.rglob("*")):
                relative = path.relative_to(ROOT)
                if any(part.startswith(".") for part in relative.parts):
                    continue
                if path.is_symlink():
                    raise SystemExit(f"Unexpected symlink in plugin: {relative}")
                if path.is_file():
                    entry = ZipInfo(relative.as_posix())
                    entry.external_attr = 0o100644 << 16
                    archive.writestr(entry, path.read_bytes(), compress_type=ZIP_DEFLATED)

        if archive_path.stat().st_size >= 20 * 1024 * 1024:
            raise SystemExit("The ZIP exceeds the updater's download limit.")
        manifest["sha256"] = hashlib.sha256(archive_path.read_bytes()).hexdigest()
        target = output / filename
        if target.exists():
            if hashlib.sha256(target.read_bytes()).hexdigest() != manifest["sha256"]:
                raise SystemExit(f"{target} already exists with different contents. Bump the plugin version.")
        else:
            archive_path.replace(target)

        manifest_file = Path(staging) / "manifest.json"
        manifest_file.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
        manifest_file.replace(output / manifest_file.name)

    print(target)
    print(output / "manifest.json")


if __name__ == "__main__":
    main()
