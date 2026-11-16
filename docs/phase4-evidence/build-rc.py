#!/usr/bin/env python3
"""Phase 4 QA: build the Release Candidate ZIP from an isolated staging copy.

The staging tree is assembled OUTSIDE the repository (the working source tree
is never touched); this script only packages it.

Rules (mirroring publish.ps1's archive contract):
  - every entry lives under ``synergy-role-manager/``
  - forward slashes only, no backslashes, no directory entries
  - no absolute paths / ``..`` components / double slashes

Usage:
  python docs/phase4-evidence/build-rc.py <staging-plugin-dir> <output.zip>
"""
import os
import sys
import zipfile

REQUIRED = [
    "synergy-role-manager.php",
    "readme.txt",
    "uninstall.php",
    "dist/app.js",
    "dist/app.css",
    "dist/app.asset.php",
    "dist/app.js.LICENSE.txt",
]

FORBIDDEN_PATTERNS = [
    "assets/src",
    "node_modules",
    "vendor/",
    "tests/",
    "cypress/",
    ".git/",
    "composer.json",
    "composer.lock",
    "package.json",
    "package-lock.json",
    "webpack.config.js",
    "publish.ps1",
    "docs/",
    ".phpunit.result.cache",
    ".map",
]


def main() -> int:
    if len(sys.argv) != 3:
        print(__doc__)
        return 2
    staging, out_zip = sys.argv[1], sys.argv[2]
    if not os.path.isdir(staging):
        print("staging dir not found:", staging)
        return 1

    files = []
    for root, dirs, names in os.walk(staging):
        dirs.sort()
        for name in sorted(names):
            full = os.path.join(root, name)
            rel = os.path.relpath(full, staging).replace(os.sep, "/")
            files.append((full, rel))

    problems = []
    for _, rel in files:
        if "\\" in rel or rel.startswith("/") or ".." in rel.split("/") or "//" in rel:
            problems.append("unsafe path: " + rel)
        for pat in FORBIDDEN_PATTERNS:
            if pat in rel:
                problems.append("forbidden content (%s): %s" % (pat, rel))

    present = {rel for _, rel in files}
    for req in REQUIRED:
        if req not in present:
            problems.append("missing required file: " + req)

    if problems:
        print("PACKAGING FAILED")
        for p in problems:
            print(" -", p)
        return 1

    with zipfile.ZipFile(out_zip, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
        for full, rel in files:
            zf.write(full, "synergy-role-manager/" + rel)

    with zipfile.ZipFile(out_zip) as zf:
        entries = zf.namelist()
        bad = [e for e in entries if not e.startswith("synergy-role-manager/") or "\\" in e or e.endswith("/")]
        if bad:
            print("ZIP validation failed:", bad[:5])
            return 1
        missing = [r for r in REQUIRED if "synergy-role-manager/" + r not in entries]

    print("staged files : %d" % len(files))
    print("zip entries  : %d" % len(entries))
    print("missing      : %s" % (missing or "none"))
    print("zip size     : %d bytes" % os.path.getsize(out_zip))
    return 0


if __name__ == "__main__":
    sys.exit(main())
