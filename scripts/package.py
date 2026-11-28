"""Build the plugin ZIP from an explicit allowlist; never include runtime or site files."""

import hashlib
import json
from pathlib import Path
import re
import subprocess
import zipfile

ROOT = Path(__file__).resolve().parents[1]
MAX_ARCHIVE_BYTES = 10_000_000
HASHED_ASSET = re.compile(r"[a-z0-9][a-z0-9-]*-([0-9a-f]{12})\.(?:js|css|html)")


def write_archive_member(bundle, name, content):
    """Give release files the same metadata regardless of the local checkout."""
    info = zipfile.ZipInfo(name, (2026, 1, 1, 0, 0, 0))
    info.external_attr = 0o100644 << 16
    info.compress_type = zipfile.ZIP_DEFLATED
    bundle.writestr(info, content)


def retained_assets(root, tracked, active):
    """Only reviewed, tracked content-addressed compatibility resources enter the ZIP."""
    manifest = root / "retained-assets.json"
    if "retained-assets.json" not in tracked or manifest.is_symlink() or not manifest.is_file():
        raise RuntimeError("Retained asset manifest must be a tracked regular file")
    data = json.loads(manifest.read_text())
    if (
        not isinstance(data, dict)
        or set(data) != {"schema", "files"}
        or data["schema"] != 1
        or not isinstance(data["files"], dict)
    ):
        raise RuntimeError("Invalid retained asset manifest")
    retained = set()
    for name, digest in data["files"].items():
        match = HASHED_ASSET.fullmatch(name)
        path = root / "plugin" / name
        relative = "plugin/" + name
        if (
            match is None
            or not isinstance(digest, str)
            or re.fullmatch(r"[0-9a-f]{64}", digest) is None
            or match.group(1) != digest[:12]
            or name in active
            or relative not in tracked
            or path.is_symlink()
            or not path.is_file()
            or hashlib.sha256(path.read_bytes()).hexdigest() != digest
        ):
            raise RuntimeError("Invalid retained asset: " + name)
        retained.add(relative)
    for name in tracked:
        if name.startswith("plugin/") and HASHED_ASSET.fullmatch(name[len("plugin/") :]):
            if name not in retained and name[len("plugin/") :] not in active:
                raise RuntimeError("Undeclared tracked compatibility asset: " + name)
    return retained


def finalize_archive(candidate, archive):
    """Validate before promotion; a rejected candidate cannot replace an existing package."""
    try:
        if not 0 < candidate.stat().st_size < MAX_ARCHIVE_BYTES:
            raise RuntimeError("Plugin ZIP must be smaller than 10,000,000 bytes")
        with zipfile.ZipFile(candidate) as bundle:
            if bundle.testzip() is not None:
                raise RuntimeError("Archive CRC failed")
        if archive.exists() and archive.read_bytes() != candidate.read_bytes():
            raise RuntimeError("Refusing to replace a different package with the same version")
        candidate.replace(archive)
    finally:
        if candidate.exists():
            candidate.unlink()


def main():
    subprocess.run(["python3", str(ROOT / "scripts/check_release.py")], check=True)
    dirty = subprocess.check_output(["git", "status", "--porcelain"], cwd=ROOT, text=True).strip()
    if dirty:
        raise RuntimeError("Package only from a clean source commit")
    commit = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    version = json.loads((ROOT / "package.json").read_text())["version"]
    output = ROOT / "dist"
    output.mkdir(exist_ok=True)
    archive = output / ("markbridge-" + version + ".zip")
    tracked = set(subprocess.check_output(["git", "ls-files"], cwd=ROOT, text=True).splitlines())
    assets = json.loads((ROOT / "plugin/assets.json").read_text())
    retained = retained_assets(ROOT, tracked, set(assets.values()))
    vendor = json.loads((ROOT / "plugin/vendor-manifest.json").read_text())
    php_manifest = json.loads((ROOT / "plugin/php-converter-manifest.json").read_text())
    if php_manifest.get("schema") != 2 or not php_manifest.get("files"):
        raise RuntimeError("PHP conversion build manifest is missing")
    php_files = php_manifest["files"]
    generated = (
        {
            "assets.json",
            "runtime-contract.json",
            "vendor-manifest.json",
            "php-converter-manifest.json",
            "kernel.js",
            "emoji.js",
        }
        | set(assets.values())
        | set(vendor)
        | set(php_files)
    )
    for name in generated:
        path = Path(name)
        if (
            path.is_absolute()
            or ".." in path.parts
            or not (ROOT / "plugin" / path).is_file()
            or (ROOT / "plugin" / path).is_symlink()
        ):
            raise RuntimeError("Invalid generated package path: " + name)
    for name, digest in vendor.items():
        if (
            not name.startswith(("vendor/mathjax-4.1.3/", "vendor/mathjax-newcm-font/"))
            or hashlib.sha256((ROOT / "plugin" / name).read_bytes()).hexdigest() != digest
        ):
            raise RuntimeError("Vendor build manifest mismatch: " + name)
    for name, digest in php_files.items():
        if (
            not name.startswith("includes/php-converter/")
            or hashlib.sha256((ROOT / "plugin" / name).read_bytes()).hexdigest() != digest
        ):
            raise RuntimeError("PHP conversion build manifest mismatch: " + name)
    allowed = {
        name
        for name in tracked
        if name.startswith(("plugin/", "docs/"))
        and not name.startswith("plugin/includes/php-converter/src/")
        and not (name.startswith("plugin/") and HASHED_ASSET.fullmatch(name[len("plugin/") :]))
    }
    allowed |= retained
    allowed |= {"plugin/" + name for name in generated}
    allowed |= {"LICENSE", "NOTICE.md", "README.md", "CHANGELOG.md", "CONTRIBUTING.md"}
    for directory in ["plugin", "docs"]:
        for path in (ROOT / directory).rglob("*"):
            name = str(path.relative_to(ROOT))
            if path.is_symlink():
                raise RuntimeError("Symlinks are not release files: " + name)
            if directory == "plugin" and name.startswith(
                ("plugin/includes/php-converter/src/", "plugin/includes/php-converter/vendor/")
            ):
                continue
            if path.is_file() and name not in allowed:
                # Old content-hashed UI outputs are never part of the current package.
                if (
                    directory == "plugin"
                    and path.parent == ROOT / "plugin"
                    and __import__("re").search(r"-[a-f0-9]{12}\.", path.name)
                ):
                    continue
                raise RuntimeError("Unexpected untracked release file: " + name)
    files = {
        (
            "markbridge/" + name[len("plugin/") :]
            if name.startswith("plugin/")
            else "markbridge/" + name
        ): ROOT
        / name
        for name in sorted(allowed)
    }
    manifest = {
        "schema": 1,
        "version": version,
        "source_commit": commit,
        "files": {
            name[len("markbridge/") :]: hashlib.sha256(path.read_bytes()).hexdigest()
            for name, path in sorted(files.items())
        },
    }
    manifest_bytes = (json.dumps(manifest, indent=2, sort_keys=True) + "\n").encode()
    candidate = archive.with_suffix(".zip.tmp")
    with zipfile.ZipFile(candidate, "w", zipfile.ZIP_DEFLATED) as bundle:
        write_archive_member(bundle, "markbridge/release-manifest.json", manifest_bytes)
        for name, path in sorted(files.items()):
            write_archive_member(bundle, name, path.read_bytes())
    finalize_archive(candidate, archive)
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    archive.with_suffix(".zip.sha256").write_text(digest + "  " + archive.name + "\n")
    archive.with_suffix(".manifest.json").write_bytes(manifest_bytes)
    print("Created and CRC-verified:", archive.name, len(files), "files")


if __name__ == "__main__":
    main()
