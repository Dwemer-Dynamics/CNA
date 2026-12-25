#!/usr/bin/env python3
"""Build KAGRENAC v2 release archives and kagrenac-release.json from tracked git files (Python 3 stdlib)."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import zipfile


def run(*args, cwd=None):
    result = subprocess.run(args, cwd=cwd, capture_output=True, check=True)
    return result.stdout.decode("utf-8").strip()


def relative(value):
    if not isinstance(value, str) or not value or len(value) > 200 or "\\" in value:
        raise ValueError(f"Invalid relative POSIX path: {value!r}")
    if any(not re.fullmatch(r"[A-Za-z0-9_][A-Za-z0-9._-]*", p) for p in value.split("/")):
        raise ValueError(f"Path contains hidden or unsupported segment: {value!r}")
    if any(p.endswith(".") or re.fullmatch(r"(?i:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])", p.split(".")[0]) for p in value.split("/")):
        raise ValueError(f"Path contains Windows device name or trailing dot: {value!r}")
    return value


def matches(path, pattern):
    segments = pattern.split("/")
    parts = path.split("/")

    def visit(i, j):
        if i == len(segments):
            return j == len(parts)
        if segments[i] == "**":
            return visit(i + 1, j) or (j < len(parts) and visit(i, j + 1))
        expr = re.escape(segments[i]).replace(r"\*", "[^/]*").replace(r"\?", "[^/]")
        return j < len(parts) and re.fullmatch(expr, parts[j]) is not None and visit(i + 1, j + 1)

    return visit(0, 0)


def collect_files(repo_root: Path, tracked: list[str], spec: dict) -> list[tuple[str, Path]]:
    root = spec.get("root", ".").rstrip("/")
    includes = spec.get("include", [])
    excludes = spec.get("exclude", [])
    selected = []
    for rel in sorted(tracked):
        if root != ".":
            prefix = root + "/"
            if not rel.startswith(prefix):
                continue
            pkg_rel = rel[len(prefix):]
        else:
            pkg_rel = rel
        if not any(matches(pkg_rel, pat) for pat in includes):
            continue
        if any(matches(pkg_rel, pat) for pat in excludes):
            continue
        relative(pkg_rel)
        selected.append((pkg_rel, repo_root / rel))
    if not selected:
        raise ValueError(f"Package spec under root {root!r} matched 0 files.")
    return selected


def build_zip(out_zip: Path, items: list[tuple[str, Path]]) -> dict:
    receipts = []
    with zipfile.ZipFile(out_zip, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
        for pkg_rel, disk_path in items:
            data = disk_path.read_bytes()
            info = zipfile.ZipInfo(pkg_rel, date_time=(2026, 1, 1, 0, 0, 0))
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = (0o100644 << 16)
            zf.writestr(info, data)
            receipts.append({
                "path": pkg_rel,
                "sha256": hashlib.sha256(data).hexdigest(),
                "size": len(data),
            })
    zip_bytes = out_zip.read_bytes()
    return {
        "asset": out_zip.name,
        "sha256": hashlib.sha256(zip_bytes).hexdigest(),
        "size": len(zip_bytes),
        "files": receipts,
    }


def main():
    parser = argparse.ArgumentParser(description="Build KAGRENAC v2 release assets for CNA.")
    parser.add_argument("--version", required=True, help="Release tag (e.g. v1.0.1)")
    parser.add_argument("--out", required=True, help="Output directory for ZIPs and kagrenac-release.json")
    parser.add_argument("--commit", help="Override commit SHA (defaults to git HEAD)")
    args = parser.parse_args()

    repo_root = Path(__file__).resolve().parent.parent
    manifest = json.loads((repo_root / "dwemer-mod.json").read_text(encoding="utf-8"))
    if manifest.get("schema_version") != 2:
        raise SystemExit("dwemer-mod.json must have schema_version 2.")

    commit = args.commit or run("git", "rev-parse", "HEAD", cwd=repo_root)
    tracked = run("git", "ls-files", cwd=repo_root).splitlines()
    out_dir = Path(args.out).resolve()
    out_dir.mkdir(parents=True, exist_ok=True)

    mod_id = manifest["id"]
    server_files = collect_files(repo_root, tracked, manifest["distribution"]["server"])
    client_files = collect_files(repo_root, tracked, manifest["distribution"]["client"])

    server_pkg = build_zip(out_dir / f"{mod_id}-server.zip", server_files)
    client_pkg = build_zip(out_dir / f"{mod_id}-client.zip", client_files)

    descriptor = {
        "schema_version": 1,
        "repository": manifest["project_url"].rstrip("/"),
        "commit": commit,
        "version": args.version,
        "manifest": manifest,
        "packages": {
            "server": server_pkg,
            "client": client_pkg,
        },
    }
    desc_path = out_dir / "kagrenac-release.json"
    desc_bytes = (json.dumps(descriptor, indent=2) + "\n").encode("utf-8")
    desc_path.write_bytes(desc_bytes)
    desc_sha = hashlib.sha256(desc_bytes).hexdigest()

    print(f"Built release {args.version} @ {commit}")
    print(f"  server: {server_pkg['asset']} ({len(server_pkg['files'])} files, {server_pkg['size']} bytes)")
    print(f"  client: {client_pkg['asset']} ({len(client_pkg['files'])} files, {client_pkg['size']} bytes)")
    print(f"  descriptor: {desc_path} (sha256={desc_sha})")


if __name__ == "__main__":
    main()
