#!/usr/bin/env python3
"""Builds the GitHub release notes for one version from the two package CHANGELOGs.

Usage: release-notes.py <version> [<summary>]

Reads the CHANGELOGs under $CHANGELOG_ROOT (default: the repository this script
is in), so the release workflow can read them as they are at the tag.

Layout (the same as every Canary release so far):

    <summary>

    Released on <Month D, YYYY>.

    ## Shopware plugin (`yorvolabs/canary-bridge-shopware`)
    <bridge CHANGELOG section, headings one level down>

    ## Core library (`yorvolabs/canary`)
    <core CHANGELOG section, headings one level down>

The summary line is, in this order: the <summary> argument; the text under a
"### Summary" heading in either CHANGELOG's section for the version (that
heading is not repeated in the notes); or an HTML comment asking for one, in
which case a GitHub Actions warning is printed to stderr.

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


SUMMARY_HEADING = re.compile(r"^### Summary[ \t]*\n(.*?)(?=^### |\Z)", re.M | re.S)


def section(path: pathlib.Path, version: str) -> tuple[str, str, str | None]:
    """Returns (date, body, summary) of the version's section.

    The body has its headings one level down and no "### Summary" part; summary
    is that part's text as one line, or None.
    """
    text = path.read_text(encoding="utf-8")
    heading = re.compile(r"^## \[" + re.escape(version) + r"\] — (\d{4}-\d{2}-\d{2})[ \t]*$", re.M)
    match = heading.search(text)
    if match is None:
        sys.exit(f"{path.relative_to(ROOT)}: no '## [{version}] — YYYY-MM-DD' section")

    rest = text[match.end():]
    end = re.search(r"^## \[", rest, re.M)
    body = (rest[: end.start()] if end else rest).strip()

    summary = None
    found = SUMMARY_HEADING.search(body)
    if found is not None:
        summary = " ".join(found.group(1).split()) or None
        body = (body[: found.start()] + body[found.end():]).strip()

    if not body:
        sys.exit(f"{path.relative_to(ROOT)}: the {version} section is empty")

    body = re.sub(r"^(#{3,5}) ", lambda m: "#" + m.group(1) + " ", body, flags=re.M)
    return match.group(1), body, summary


def main() -> None:
    if len(sys.argv) not in (2, 3):
        sys.exit("usage: release-notes.py <version> [<summary>]")
    version = sys.argv[1].removeprefix("v")

    sections = [(title, package, *section(path, version)) for title, package, path in PACKAGES]
    dates = {date for _, _, date, _, _ in sections}
    if len(dates) != 1:
        sys.exit(f"the CHANGELOGs give different dates for {version}: {', '.join(sorted(dates))}")

    summary = sys.argv[2].strip() if len(sys.argv) == 3 else ""
    if not summary:
        summary = next((s for _, _, _, _, s in sections if s), "")
    if not summary:
        summary = SUMMARY_PLACEHOLDER
        print(f"::warning::No summary for {version}: add a '### Summary' section to the CHANGELOG, "
              "or write the summary line in the draft before publishing.", file=sys.stderr)

    date = datetime.date.fromisoformat(dates.pop())
    parts = [summary, f"Released on {date:%B} {date.day}, {date.year}."]
    for title, package, _, body, _ in sections:
        parts.append(f"## {title} (`{package}`)\n\n{body}")

    print("\n\n".join(parts))


if __name__ == "__main__":
    main()
