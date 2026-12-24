#!/usr/bin/env python3

import ftplib
import hashlib
import http.client
import io
import json
import os
import re
import ssl
import sys
import time
from pathlib import Path
from uuid import uuid4


HOST = "th-lod.org"
PREFIX = "/plugin-updates/htl-shop-tools/"
MANIFEST = "manifest.json"
VERSION_PATTERN = r"[0-9]+\.[0-9]+\.[0-9]+"


class PassiveTLS(ftplib.FTP_TLS):
    def makepasv(self):
        # EPSV keeps the data connection on the same host as the TLS control connection.
        try:
            response = self.sendcmd("EPSV")
        except ftplib.error_perm:
            return super().makepasv()
        return ftplib.parse229(response, self.sock.getpeername())


def version_number(value):
    if not isinstance(value, str) or not re.fullmatch(VERSION_PATTERN, value):
        raise SystemExit("Expected a plugin version in X.Y.Z form.")
    return tuple(map(int, value.split(".")))


def publish_file(ftp, name, data):
    temporary = f".upload-{uuid4().hex}"
    try:
        ftp.storbinary(f"STOR {temporary}", io.BytesIO(data))
        ftp.rename(temporary, name)
    except Exception:
        try:
            ftp.delete(temporary)
        except ftplib.all_errors:
            pass
        raise


def remote_size(ftp, name):
    ftp.voidcmd("TYPE I")
    try:
        return ftp.size(name)
    except ftplib.error_perm as error:
        if not str(error).startswith("550"):
            raise
        return None


def verify_public_file(name, expected):
    for attempt in range(5):
        connection = http.client.HTTPSConnection(HOST, timeout=15)
        try:
            connection.request("GET", PREFIX + name, headers={"Cache-Control": "no-cache"})
            response = connection.getresponse()
            if response.status == 200 and response.read(len(expected) + 1) == expected:
                return
        except (OSError, http.client.HTTPException):
            pass
        finally:
            connection.close()
        if attempt < 4:
            time.sleep(3)
    raise SystemExit(f"Could not verify the exact public file over HTTPS: {name}")


def main():
    release = Path(sys.argv[1])
    manifest_bytes = (release / MANIFEST).read_bytes()
    manifest = json.loads(manifest_bytes)
    requested_version = os.environ["RELEASE_VERSION"]
    version = version_number(requested_version)
    if requested_version != manifest["version"]:
        raise SystemExit("The requested version does not match the built plugin.")
    name = f"htl-shop-tools-{requested_version}.zip"
    package = (release / name).read_bytes()
    if (
        manifest["package"] != f"https://{HOST}{PREFIX}{name}"
        or hashlib.sha256(package).hexdigest() != manifest["sha256"]
    ):
        raise SystemExit("The built plugin does not match its manifest.")

    with PassiveTLS(context=ssl.create_default_context(), timeout=20) as ftp:
        ftp.connect(os.environ["HTL_FTPS_HOST"], 21)
        ftp.login(os.environ["HTL_FTPS_USER"], os.environ["HTL_FTPS_PASSWORD"])
        ftp.prot_p()
        existing_size = remote_size(ftp, MANIFEST)
        if existing_size is not None:
            if existing_size > 8192:
                raise SystemExit("The published manifest is larger than expected.")
            previous = io.BytesIO()
            ftp.retrbinary(f"RETR {MANIFEST}", previous.write)
            previous_manifest = json.loads(previous.getvalue())
            if version_number(previous_manifest["version"]) > version:
                raise SystemExit("Refusing to replace a newer published version.")
            if previous_manifest["version"] == requested_version and previous_manifest != manifest:
                raise SystemExit("This version already has a different published manifest.")

        if remote_size(ftp, name) is None:
            publish_file(ftp, name, package)
        verify_public_file(name, package)
        print(f"Verified the published package: {name}")

        publish_file(ftp, MANIFEST, manifest_bytes)
        verify_public_file(MANIFEST, manifest_bytes)
        print(f"Verified the public manifest for {requested_version}")


if __name__ == "__main__":
    main()
