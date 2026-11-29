#!/usr/bin/env python3
"""Rewrites a law-school course's lesson bodies in WordPress into a readable shape.

The imported lessons are a raw dump of the course data: "Volume / Title / Tag /
Refresher / Rules ..." with doubled bullets, and the picture inside a preserved
block the builder cannot edit. This writes each lesson again from the course's own
data (study-data.json) in the builder's own markup, so it is editable in the
builder and the old files can go:

    ## In 30 seconds        the refresher
    ## The rules            one sub-heading per rule
    ## The scene            the scene, and the chapter's picture (a media upload)
    ## Work the problem     the problem, and the analysis behind a "model answer"

SAFE BY DEFAULT. Without --apply it reads WordPress and prints what it would write
(add --show N to print lesson N in full). With --apply it:

  * saves each lesson's current body to a backup file first, so any lesson can be put back;
  * only replaces a body that still looks like the import (a preserved block and at most
    the lines this tooling added), never one an author has edited since;
  * never deletes a file from WordPress or from the repo;
  * is safe to run again.

Only Contracts so far; the other eight courses have their own data shapes.
Needs the Python 3 standard library only. The password is read from WP_PASSWORD.

  WP_PASSWORD=... python3 scripts/rewrite-lessons.py --wp http://localhost:8080 --user admin --show 1
"""
import argparse
import hashlib
import importlib.util
import json
import os
import re
import sys
import urllib.parse
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent

# The WordPress client, the title matching and the upload state are the migration script's.
_spec = importlib.util.spec_from_file_location("migrate", REPO / "scripts/migrate-course-media.py")
migrate = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(migrate)

COURSES = {
    "contracts": {"program": 569, "data": REPO / "apps/web/src/components/study/courses/contracts/study-data.json"},
}

MARKER = re.compile(r"^(#{1,6} |- |> |! |@ |!\[|\[\[)")


def line(text):
    """One line of plain text for the builder, collapsed. One that would be taken for a marker stops the run."""
    text = " ".join(str(text).split())
    if MARKER.match(text):
        raise SystemExit(f"This text would be read as builder markup, not as text: {text[:60]!r}")
    return text


def lesson_body(section, picture=None):
    """A lesson's body in the builder's markup, from one section of the course data."""
    hypo = list(section.get("hypo") or [])
    parts = []

    if section.get("refresher"):
        parts += ["## In 30 seconds", line(section["refresher"])]

    rules = section.get("rules") or []
    if rules:
        parts.append("## The rules")
        for title, text in rules:
            parts += [f"### {line(title)}", line(text)]

    if section.get("scene") or picture:
        parts.append("## The scene")
        if section.get("scene"):
            parts.append(line(section["scene"]))
        if picture:
            parts.append(picture)

    if hypo:
        parts += ["## Work the problem", line(hypo[0])]
        # One "! " line is ONE "Reveal model answer". (Two "! " lines are read back as this same
        # single line, and a blank line between them would make two boxes.)
        answer = ""
        if len(hypo) > 1:
            answer = "**Analysis.** " + line(hypo[1])
        if len(hypo) > 2:
            answer += " **Changed fact.** " + line(hypo[2])
        if answer:
            parts.append("! " + answer)

    return "\n\n".join(parts).strip()


def earlier_body(section, picture=None):
    """The shape this script wrote first: two separate answer boxes. Recognised so it can be replaced."""
    hypo = list(section.get("hypo") or [])
    current = lesson_body(section, picture)
    if len(hypo) < 2:
        return current
    tail = "\n\n".join(
        ["! " + line(hypo[1])] + (["! Changed fact: " + line(hypo[2])] if len(hypo) > 2 else [])
    )
    return current.split("\n\n! **Analysis.**")[0] + "\n\n" + tail


def still_the_import(body, tokens):
    """True when the body is what the import left: a preserved block, plus at most our own picture lines."""
    rest = [row.strip() for row in body.split("\n") if row.strip()]
    rest = [row for row in rest if not row.startswith("[[block:") and row not in tokens]
    return not rest


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--wp", required=True)
    parser.add_argument("--user", required=True)
    parser.add_argument("--only", choices=sorted(COURSES), default="contracts")
    parser.add_argument("--program", type=int, help="Override the programme id.")
    parser.add_argument("--assets", default=str(REPO / "apps/web/course-assets"))
    parser.add_argument("--state", default=str(REPO / "scripts/.migrate-course-media.state.json"))
    parser.add_argument("--backup", default=str(REPO / "scripts/.rewrite-lessons.backup.json"))
    parser.add_argument("--show", type=int, metavar="N", help="Print lesson N (1-based) in full.")
    parser.add_argument("--apply", action="store_true", help="Actually write. Without it, nothing is written.")
    args = parser.parse_args()

    password = os.environ.get("WP_PASSWORD")
    if not password:
        sys.exit("Set WP_PASSWORD in the environment.")
    host = urllib.parse.urlparse(args.wp)
    if host.scheme != "https" and host.hostname not in ("localhost", "127.0.0.1"):
        sys.exit("Refusing to send a password over plain http to " + args.wp)

    course = COURSES[args.only]
    program_id = args.program or course["program"]
    sections = json.loads(course["data"].read_text())["sections"]
    assets = Path(args.assets)
    state_path = Path(args.state)
    state = json.loads(state_path.read_text()) if state_path.exists() else {}
    backup_path = Path(args.backup)
    backup = json.loads(backup_path.read_text()) if backup_path.exists() else {}

    wp = migrate.WordPress(args.wp, args.user, password)
    tree = wp.get(f"/platform-cle/v1/authoring/programs/{program_id}/tree")
    modules, ambiguous = migrate.modules_by_title(tree)
    print(("APPLYING to " if args.apply else "DRY RUN against ") + args.wp + f"\n== {args.only} (programme {program_id}: {tree.get('title')!r})\n")

    # A picture already uploaded by the migration script is reused (by its checksum); one that
    # was never uploaded is left out of the lesson rather than uploaded here.
    own_tokens = {entry["token"] for key, entry in state.items() if key.startswith(args.wp + "|")}
    written = skipped = 0

    for index, section in enumerate(sections, start=1):
        key = migrate.norm(section["title"])
        label = f"{index:2}. {section['title']}"
        if key not in modules:
            print(f"   SKIP {label}: " + ("title appears more than once" if key in ambiguous else "no module with that title"))
            skipped += 1
            continue
        module_id = modules[key][0]

        picture = None
        name = Path(section.get("art") or "").name
        file = assets / "study-art" / name if name else None
        if file and file.exists():
            entry = state.get(f"{args.wp}|{hashlib.sha256(file.read_bytes()).hexdigest()}")
            picture = entry["token"] if entry else None

        new_body = lesson_body(section, picture)
        node = wp.get(f"/platform-cle/v1/authoring/nodes/{module_id}")
        old_body = node.get("body", "")

        if args.show == index:
            print(f"--- lesson {index}, module {module_id}\n--- now:\n{old_body}\n--- would be:\n{new_body}\n")
        if old_body.strip() == new_body.strip():
            print(f"   same {label}")
            continue
        ours = old_body.strip() == earlier_body(section, picture).strip()
        if not ours and not still_the_import(old_body, own_tokens) and old_body.strip() != new_body.strip():
            print(f"   SKIP {label}: the body has been edited since the import; left alone")
            skipped += 1
            continue
        if not picture and name:
            print(f"   note {label}: picture {name} is not uploaded; the lesson is written without it")

        if args.apply:
            backup.setdefault(str(module_id), old_body)
            backup_path.write_text(json.dumps(backup, indent=2))
            wp.patch(f"/platform-cle/v1/authoring/nodes/{module_id}", {"body": new_body})
            print(f"   wrote {label} (module {module_id})")
        else:
            print(f"   would write {label} (module {module_id}, {len(new_body)} characters)")
        written += 1

    print(f"\n{'Wrote' if args.apply else 'Would write'} {written} lesson(s); {skipped} skipped.")
    if args.apply:
        print(f"Old bodies are saved in {backup_path}.")
    else:
        print("Nothing was written. Add --apply to do it.")


if __name__ == "__main__":
    main()
