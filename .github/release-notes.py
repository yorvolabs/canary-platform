#!/usr/bin/env python3
"""Builds the GitHub release notes for one version from the two package CHANGELOGs.

Usage: release-notes.py <version> [<summary>]

Reads the CHANGELOGs under $CHANGELOG_ROOT (default: the repository this script
is in), so the release workflow can read them as they are at the tag.

Layout (the same as every Canary release so far):

    <summary, or an HTML comment asking for one>

    Released on <Month D, YYYY>.

    ## Shopware plugin (`yorvolabs/canary-bridge-shopware`)
    <bridge CHANGELOG section, headings one level down>

    ## Core library (`yorvolabs/canary`)
    <core CHANGELOG section, headings one level down>

Fails when either CHANGELOG has no "## [<version>] — <date>" section, or the two
dates differ: both packages are released together, from one tag.
"""

import datetime
import os
import pathlib
import re
import sys

ROOT = pathlib.Path(os.environ.get("CHANGELOG_ROOT") or pathlib.Path(__file__).resolve().parent.parent)
PACKAGES = [
    ("Shopware plugin", "yorvolabs/canary-bridge-shopware", ROOT / "src/YorvoLabs/Bridge/Shopware/CHANGELOG.md"),
    ("Core library", "yorvolabs/canary", ROOT / "src/YorvoLabs/Canary/CHANGELOG.md"),
]
SUMMARY_PLACEHOLDER = "<!-- One-line summary of this release: write it here before publishing. -->"


def section(path: pathlib.Path, version: str) -> tuple[str, str]:
    """Returns (date, body) of the version's section, body with headings one level down."""
    text = path.read_text(encoding="utf-8")
    heading = re.compile(r"^## \[" + re.escape(version) + r"\] — (\d{4}-\d{2}-\d{2})[ \t]*$", re.M)
    match = heading.search(text)
    if match is None:
        sys.exit(f"{path.relative_to(ROOT)}: no '## [{version}] — YYYY-MM-DD' section")

    rest = text[match.end():]
    end = re.search(r"^## \[", rest, re.M)
    body = (rest[: end.start()] if end else rest).strip()
    if not body:
        sys.exit(f"{path.relative_to(ROOT)}: the {version} section is empty")

    body = re.sub(r"^(#{3,5}) ", lambda m: "#" + m.group(1) + " ", body, flags=re.M)
    return match.group(1), body


def main() -> None:
    if len(sys.argv) not in (2, 3):
        sys.exit("usage: release-notes.py <version> [<summary>]")
    version = sys.argv[1].removeprefix("v")
    summary = sys.argv[2].strip() if len(sys.argv) == 3 and sys.argv[2].strip() else SUMMARY_PLACEHOLDER

    sections = [(title, package, *section(path, version)) for title, package, path in PACKAGES]
    dates = {date for _, _, date, _ in sections}
    if len(dates) != 1:
        sys.exit(f"the CHANGELOGs give different dates for {version}: {', '.join(sorted(dates))}")

    date = datetime.date.fromisoformat(dates.pop())
    parts = [summary, f"Released on {date:%B} {date.day}, {date.year}."]
    for title, package, _, body in sections:
        parts.append(f"## {title} (`{package}`)\n\n{body}")

    print("\n\n".join(parts))


if __name__ == "__main__":
    main()
