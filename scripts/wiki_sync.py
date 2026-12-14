"""Generate curated user documentation and safely apply it to an initialized Wiki."""

import argparse
import hashlib
import json
import posixpath
import re
from pathlib import Path
from urllib.parse import quote, unquote, urlsplit

PAGES = {
    "docs/GETTING-STARTED.md": ("Getting-Started", "快速开始"),
    "docs/INSTALL.md": ("Installation", "安装与升级"),
    "docs/USAGE.md": ("Usage", "编辑与发布"),
    "docs/TEACHING.md": ("Teaching", "教学内容"),
    "docs/TROUBLESHOOTING.md": ("Troubleshooting", "常见问题"),
    "docs/EMOJI-PACKS.md": ("Emoji-Packs", "图片表情"),
    "docs/RUNTIME.md": ("Runtime", "服务器配置"),
    "CHANGELOG.md": ("Changelog", "更新记录"),
}
MANIFEST = ".markbridge-wiki.json"
BOOTSTRAP_HOME = "初始化"


def digest(data):
    return hashlib.sha256(data).hexdigest()


def should_publish(version, event, ref, requested=False):
    """Keep prerelease main preview-only unless a maintainer explicitly publishes it."""
    stable = isinstance(version, str) and re.fullmatch(
        r"(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)", version
    )
    return ref == "refs/heads/main" and (
        (event == "push" and bool(stable)) or (event == "workflow_dispatch" and requested is True)
    )


def rewrite_markdown(text, source, repository, sha):
    """Rewrite destinations, leaving fenced/inline code and absolute URLs intact."""
    wiki = f"https://github.com/{repository}/wiki"

    def destination(target, image=False):
        parsed = urlsplit(target)
        if parsed.scheme or parsed.netloc or not parsed.path:
            return target
        path = posixpath.normpath(posixpath.join(posixpath.dirname(source), unquote(parsed.path)))
        if path == ".." or path.startswith("../") or path.startswith("/"):
            raise ValueError(f"Link escapes repository in {source}: {target}")
        suffix = (f"?{parsed.query}" if parsed.query else "") + (
            f"#{parsed.fragment}" if parsed.fragment else ""
        )
        if path in PAGES and not image:
            return f"{wiki}/{PAGES[path][0]}{suffix}"
        if image:
            return f"https://raw.githubusercontent.com/{repository}/{sha}/{quote(path)}{suffix}"
        return f"https://github.com/{repository}/blob/{sha}/{quote(path)}{suffix}"

    image_refs = {
        match[1].strip().lower() for match in re.finditer(r"!\[[^\]]*\]\[([^\]]+)\]", text)
    }

    def rewrite_line(line):
        # Reference definitions and inline links support <dest> and optional titles.
        line = re.sub(
            r"^( {0,3}\[(?!\^)[^\]]+\]:\s*)(<?)([^\s>]+)(>?)(.*)$",
            lambda m: m[1]
            + m[2]
            + destination(m[3], re.search(r"\[([^\]]+)\]", m[1])[1].strip().lower() in image_refs)
            + m[4]
            + m[5],
            line,
        )
        return re.sub(
            r"(!?\[[^\]\n]*\]\(\s*)(<?)([^\s)>]+)(>?)([^)\n]*\))",
            lambda m: m[1] + m[2] + destination(m[3], m[1].startswith("!")) + m[4] + m[5],
            line,
        )

    output = []
    fence = None
    for line in text.splitlines(keepends=True):
        marker = re.match(r"^ {0,3}(`{3,}|~{3,})(.*)$", line)
        if fence:
            output.append(line)
            if (
                marker
                and marker[1][0] == fence[0]
                and len(marker[1]) >= len(fence)
                and not marker[2].strip()
            ):
                fence = None
            continue
        if marker:
            fence = marker[1]
            output.append(line)
            continue
        if line.startswith(("    ", "\t")):
            output.append(line)
            continue
        # Code spans are literals, even when they contain Markdown-looking links.
        runs = list(re.finditer(r"`+", line))
        cursor = 0
        index = 0
        while index < len(runs):
            opening = runs[index]
            closing = next(
                (j for j in range(index + 1, len(runs)) if runs[j][0] == opening[0]),
                None,
            )
            if closing is None:
                index += 1
                continue
            output.append(rewrite_line(line[cursor : opening.start()]))
            cursor = runs[closing].end()
            output.append(line[opening.start() : cursor])
            index = closing + 1
        output.append(rewrite_line(line[cursor:]))
    return "".join(output)


def generate(root, output, repository, sha):
    if not re.fullmatch(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+", repository):
        raise ValueError("Expected repository owner/name")
    if not re.fullmatch(r"[0-9a-f]{40}", sha):
        raise ValueError("Expected full 40-character source commit SHA")
    if output.exists():
        raise ValueError("Output must be a fresh staging directory")
    version = json.loads((root / "package.json").read_text(encoding="utf-8"))["version"]
    pages = {}
    for source, (page, _) in PAGES.items():
        text = (root / source).read_text(encoding="utf-8")
        footer = f"\n\n---\n[使用手册首页](https://github.com/{repository}/wiki) · [编辑本文](https://github.com/{repository}/blob/{sha}/{source})\n"
        pages[f"{page}.md"] = rewrite_markdown(text, source, repository, sha) + footer
    wiki = f"https://github.com/{repository}/wiki"
    groups = (
        ("开始使用", ("Getting-Started", "Usage", "Teaching")),
        ("遇到问题", ("Troubleshooting",)),
        ("管理站点", ("Installation", "Runtime", "Emoji-Packs")),
        ("版本信息", ("Changelog",)),
    )
    titles = {page: title for page, title in PAGES.values()}
    navigation = "\n".join(
        f"### {heading}\n\n" + "".join(f"- [{titles[page]}]({wiki}/{page})\n" for page in names)
        for heading, names in groups
    )
    pages["Home.md"] = (
        "# MarkBridge 使用手册\n\n"
        "用 Markdown 写作，也能在 WordPress 可视化编辑器中继续修改。"
        "保存时，MarkBridge 会一起保存 Markdown 原文和对应区块。\n\n"
        + f"**适用版本：MarkBridge {version}。** 本手册介绍该版本的安装、写作和维护方法。"
        "历史变化见更新记录；手册随 main 更新，若安装较旧版本，请阅读该 Release 对应的文档。\n\n"
        + "## 从哪里开始\n\n"
        + "| 你想做什么 | 从这里开始 |\n| --- | --- |\n"
        + f"| 站点已安装好，开始第一篇文章 | [快速开始：上传 Markdown]({wiki}/Getting-Started) |\n"
        + f"| 修改已有文章，添加公式、任务列表或脚注 | [编辑与发布]({wiki}/Usage) |\n"
        + f"| 找不到按钮、无法保存或遇到冲突 | [常见问题]({wiki}/Troubleshooting) |\n"
        + f"| 在自己的站点安装或升级 | [安装与升级]({wiki}/Installation) |\n\n"
        + "作者可直接在 WordPress 后台写作。管理员安装前请核对 WordPress 版本和 PHP 扩展。"
        "新安装默认使用包内 PHP 转换器，启用插件后可在 **设置 → MarkBridge** 查看诊断结果。\n\n"
        + "升级会保留原有转换方案。使用 Node 的站点还需检查"
        + f"[Node 运行环境]({wiki}/Runtime)与目标版本是否匹配。\n\n"
        + "## 手册目录\n\n"
        + navigation
        + f"\n[下载插件](https://github.com/{repository}/releases) · "
        + f"[验证范围](https://github.com/{repository}/blob/{sha}/docs/VALIDATION.md)\n\n"
        + f"文档由仓库同步；[对应源码 `{sha[:12]}`](https://github.com/{repository}/tree/{sha})。\n"
    )
    pages["_Sidebar.md"] = f"[使用手册首页]({wiki}/Home)\n\n" + navigation
    output.mkdir(parents=True)
    hashes = {}
    for name, text in pages.items():
        data = text.encode("utf-8")
        (output / name).write_bytes(data)
        hashes[name] = digest(data)
    (output / MANIFEST).write_text(
        json.dumps({"schema": 1, "source_sha": sha, "files": hashes}, indent=2) + "\n",
        encoding="utf-8",
    )


def manifest(directory):
    if (directory / MANIFEST).is_symlink():
        raise ValueError("Refusing Wiki manifest symlink")
    data = json.loads((directory / MANIFEST).read_text(encoding="utf-8"))
    if data.get("schema") != 1 or not isinstance(data.get("files"), dict):
        raise ValueError("Unsupported Wiki manifest")
    for name, checksum in data["files"].items():
        if not re.fullmatch(r"[A-Za-z0-9_-]+\.md", name) or not re.fullmatch(
            r"[0-9a-f]{64}", checksum
        ):
            raise ValueError("Invalid managed file entry")
    return data


def apply(staging, wiki, bootstrap=False):
    if not wiki.is_dir() or not (wiki / ".git").exists():
        raise ValueError("Target must be an initialized Wiki Git clone")
    new = manifest(staging)
    old = manifest(wiki) if (wiki / MANIFEST).exists() else {"files": {}}
    for name, checksum in new["files"].items():
        file = staging / name
        if file.is_symlink() or not file.is_file() or digest(file.read_bytes()) != checksum:
            raise ValueError(f"Staging content does not match manifest: {name}")
    # Validate everything before writing anything. Missing/edited managed files also conflict.
    for name in set(old["files"]) | set(new["files"]):
        file = wiki / name
        if file.is_symlink():
            raise ValueError(f"Refusing Wiki symlink: {name}")
        if name in old["files"]:
            if not file.is_file() or digest(file.read_bytes()) != old["files"][name]:
                raise ValueError(
                    f"Managed Wiki page was edited or removed: {name}; reconcile in source first"
                )
        elif file.exists():
            if not (
                bootstrap and name == "Home.md" and file.read_bytes() == BOOTSTRAP_HOME.encode()
            ):
                raise ValueError(f"Unmanaged Wiki page collision: {name}")
    for name in set(old["files"]) - set(new["files"]):
        (wiki / name).unlink()
    for name in new["files"]:
        (wiki / name).write_bytes((staging / name).read_bytes())
    (wiki / MANIFEST).write_bytes((staging / MANIFEST).read_bytes())


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)
    gen = sub.add_parser("generate")
    gen.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[1])
    gen.add_argument("--output", type=Path, required=True)
    gen.add_argument("--repository", required=True)
    gen.add_argument("--sha", required=True)
    sync = sub.add_parser("apply")
    sync.add_argument("--staging", type=Path, required=True)
    sync.add_argument("--wiki", type=Path, required=True)
    sync.add_argument("--bootstrap-home", action="store_true")
    policy = sub.add_parser("publication-policy")
    policy.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[1])
    policy.add_argument("--event", required=True)
    policy.add_argument("--ref", required=True)
    policy.add_argument("--publish", choices=["true", "false"], default="false")
    args = parser.parse_args()
    try:
        if args.command == "generate":
            generate(args.root, args.output, args.repository, args.sha)
        elif args.command == "apply":
            apply(args.staging, args.wiki, args.bootstrap_home)
        else:
            version = json.loads((args.root / "package.json").read_text(encoding="utf-8"))[
                "version"
            ]
            allowed = should_publish(version, args.event, args.ref, args.publish == "true")
            print("publish=" + ("true" if allowed else "false"))
    except (ValueError, OSError) as error:
        parser.exit(1, f"Wiki sync failed: {error}\n")


if __name__ == "__main__":
    main()
