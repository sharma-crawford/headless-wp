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

All nine law-school courses.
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

STUDY = REPO / "apps/web/src/components/study/courses"
# programme ids: docs/renaissance-courses.md. "shape" names the lesson builder below.
COURSES = {
    "contracts": {"program": 569, "data": STUDY / "contracts/study-data.json", "shape": "refresher_rules"},
    "torts": {"program": 620, "data": STUDY / "torts/study-data.json", "shape": "refresher_rule"},
    "civil-procedure": {"program": 671, "data": STUDY / "civil-procedure/study-data.json", "shape": "refresher_case"},
    "property": {"program": 479, "data": STUDY / "property/study-data.json", "shape": "rules_terms"},
    "criminal-law": {"program": 524, "data": STUDY / "criminal-law/study-data.json", "shape": "rules_terms"},
    "business-associations": {"program": 179, "data": STUDY / "study-data.json", "shape": "points_trap"},
    "criminal-procedure": {"program": 221, "data": STUDY / "criminal-procedure/study-data.json", "shape": "points_tips"},
    "evidence": {"program": 275, "data": STUDY / "evidence/study-data.json", "shape": "points_practice"},
    "professional-responsibility": {
        "program": 386,
        "data": STUDY / "professional-responsibility/study-data.json",
        "shape": "points_practice",
    },
}

MARKER = re.compile(r"^(#{1,6} |- |> |! |@ |!\[|\[\[)")


def line(text):
    """One line of plain text for the builder, collapsed. One that would be taken for a marker stops the run."""
    text = " ".join(str(text).split())
    if MARKER.match(text):
        raise SystemExit(f"This text would be read as builder markup, not as text: {text[:60]!r}")
    return text


def problem(parts, hypo):
    """"Work the problem": the problem, and its analysis and changed fact behind ONE model answer."""
    hypo = list(hypo or [])
    if not hypo:
        return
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


def scene(parts, text, picture, caption=None):
    if text or picture:
        parts.append("## The scene")
        if text:
            parts.append(line(text))
        if picture:
            parts.append(picture)
        if caption:
            parts.append("*Memory cue: " + line(caption) + "*")


def refresher(parts, section):
    if section.get("refresher"):
        parts += ["## In 30 seconds", line(section["refresher"])]


def refresher_rules(section, picture=None, cases=()):
    """Contracts: a refresher, several rules, a scene, a problem."""
    parts = []
    refresher(parts, section)
    rules = section.get("rules") or []
    if rules:
        parts.append("## The rules")
        for title, text in rules:
            parts += [f"### {line(title)}", line(text)]
    scene(parts, section.get("scene"), picture)
    problem(parts, section.get("hypo"))
    return "\n\n".join(parts).strip()


def refresher_rule(section, picture=None, cases=()):
    """Torts: a refresher, one rule, a memory cue, a scene, a problem."""
    parts = []
    refresher(parts, section)
    if section.get("rule"):
        parts += ["## The rule", line(section["rule"])]
    if section.get("memory"):
        parts += ["## Remember", "> " + line(section["memory"])]
    scene(parts, section.get("scene"), picture)
    problem(parts, section.get("hypo"))
    return "\n\n".join(parts).strip()


def refresher_case(section, picture=None, cases=()):
    """Civil Procedure: a refresher, the case to know, a problem. No pictures."""
    parts = []
    refresher(parts, section)
    if section.get("case"):
        parts += ["## The case to know", line(section["case"])]
    problem(parts, section.get("hypo"))
    return "\n\n".join(parts).strip()


def rules_terms(section, picture=None, cases=()):
    """Property and Criminal Law: a one-line aim, rules, key terms, a scene with its cue, a problem."""
    parts = []
    if section.get("subtitle"):
        parts.append("*" + line(section["subtitle"]) + "*")
    rules = section.get("rules") or []
    if rules:
        parts.append("## The rules")
        for title, text in rules:
            parts += [f"### {line(title)}", line(text)]
    terms = section.get("terms") or []
    if terms:
        parts += ["## Key terms", "\n".join(f"- **{line(term)}**: {line(text)}" for term, text in terms)]
    scene(parts, section.get("scene"), picture, section.get("comic"))
    problem(parts, section.get("written"))
    return "\n\n".join(parts).strip()


def case_briefs(parts, cases):
    """The case briefs that belong to one section: a sub-heading, a list of the brief's parts, a link."""
    if not cases:
        return
    parts.append("## Case briefs")
    for case in cases:
        parts.append("### " + line(f"{case['name']}, {case['citation']}"))
        rows = [("Facts", "facts"), ("Issue", "issue"), ("Rule", "rule"), ("Holding", "holding"),
                ("Reasoning", "reasoning"), ("Exam distinction", "trap")]
        parts.append("\n".join(f"- **{label}.** {line(case[key])}" for label, key in rows if case.get(key)))
        if case.get("url"):
            parts.append(f"[Read the opinion]({case['url']})")


def points(parts, section):
    if section.get("tagline"):
        parts.append("*" + line(section["tagline"]) + "*")
    pts = section.get("points") or []
    if pts:
        parts.append("## Key points")
        for point in pts:
            parts += [f"### {line(point['title'])}", line(point["text"])]
    if section.get("example"):
        parts += ["## Try it on", line(section["example"])]


def terms_list(parts, section):
    terms = section.get("terms") or []
    if terms:
        parts += ["## Key terms", "\n".join(f"- **{line(t['term'])}**: {line(t['definition'])}" for t in terms)]


def points_trap(section, picture=None, cases=()):
    """Business Associations: key points, an example, a trap, a picture, case briefs."""
    parts = []
    points(parts, section)
    if section.get("trap"):
        parts += ["## Don't fall for it", "> " + line(section["trap"])]
    if picture:
        parts.append(picture)
        if section.get("comicAlt"):
            parts.append("*" + line(section["comicAlt"]) + "*")
    case_briefs(parts, cases)
    return "\n\n".join(parts).strip()


def points_tips(section, picture=None, cases=()):
    """Criminal Procedure: key points, an example, two counsel tips, key terms, case briefs."""
    parts = []
    points(parts, section)
    tips = [section.get("tipMale"), section.get("tipFemale")]
    tips = [tip for tip in tips if tip]
    if tips:
        parts += ["## Counsel's tips", "\n\n".join("> " + line(tip) for tip in tips)]
    terms_list(parts, section)
    case_briefs(parts, cases)
    return "\n\n".join(parts).strip()


def points_practice(section, picture=None, cases=()):
    """Evidence and Professional Responsibility: points, example, tips, terms, memory cue, practice, case briefs.

    Their comics are cells cut from shared sheets, which a lesson cannot reproduce, so only the cue's
    caption is carried over and no picture is attached."""
    parts = []
    if section.get("tagline"):
        parts.append("*" + line(section["tagline"]) + "*")
    reading = section.get("reading")
    if reading:
        parts.append("*Reading: " + (line(reading) if "Classes" in reading else "Bellin, printed pp. " + line(reading)) + "*")
    pts = section.get("points") or []
    if pts:
        parts.append("## Key points")
        for point in pts:
            parts += [f"### {line(point['title'])}", line(point["text"])]
    if section.get("example"):
        parts += ["## Try it on", line(section["example"])]
    tips = [tip for tip in section.get("tips") or [] if tip]
    if tips:
        parts += ["## Tips", "\n\n".join("> " + line(tip) for tip in tips)]
    terms_list(parts, section)
    if section.get("comicCaption"):
        parts += ["## Memory cue", "*" + line(section["comicCaption"]) + "*"]
    practice = section.get("writtenPractice")
    if practice:
        problem(parts, [practice.get("prompt"), practice.get("analysis"), practice.get("variation")])
    case_briefs(parts, cases)
    return "\n\n".join(parts).strip()


SHAPES = {f.__name__: f for f in (refresher_rules, refresher_rule, refresher_case, rules_terms, points_trap, points_tips, points_practice)}


def lesson_body(section, picture=None, shape="refresher_rules", cases=()):
    """A lesson's body in the builder's markup, from one section of the course data."""
    return SHAPES[shape](section, picture, cases)


def earlier_body(section, picture=None):
    """Contracts only: the shape this script wrote first (two answer boxes), recognised so it can be replaced."""
    hypo = list(section.get("hypo") or [])
    current = lesson_body(section, picture, "refresher_rules")
    if len(hypo) < 2:
        return current
    tail = "\n\n".join(
        ["! " + line(hypo[1])] + (["! Changed fact: " + line(hypo[2])] if len(hypo) > 2 else [])
    )
    return current.split("\n\n! **Analysis.**")[0] + "\n\n" + tail


def split_songs(body):
    """(the body without its study songs, the songs). The migration script puts each song at the end of a
    lesson as a "### Study song: ..." heading and a media line; a rewrite must keep them."""
    lines = body.split("\n")
    start = next((i for i, row in enumerate(lines) if row.startswith("### Study song:")), None)
    if start is None:
        return body, ""
    tail = [row.strip() for row in lines[start:] if row.strip()]
    if not all(row.startswith("### Study song:") or row.startswith("[[media:") for row in tail):
        return body, ""
    return "\n".join(lines[:start]).strip(), "\n\n".join(tail)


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
    parser.add_argument(
        "--upload-art",
        action="store_true",
        help="With --apply: upload a lesson's picture first when it was never uploaded, and put it in the lesson.",
    )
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
    data = json.loads(course["data"].read_text())
    sections = data["sections"]
    all_cases = data.get("cases") or []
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
        name = Path(section.get("art") or section.get("comic") or "").name
        file = assets / "study-art" / name if name else None
        sha = hashlib.sha256(file.read_bytes()).hexdigest() if file and file.exists() else None
        if sha:
            entry = state.get(f"{args.wp}|{sha}")
            picture = entry["token"] if entry else None

        cases = [case for case in all_cases if case.get("section") == index - 1]
        node = wp.get(f"/platform-cle/v1/authoring/nodes/{module_id}")
        old_body = node.get("body", "")
        # Songs the migration attached at the end of a lesson are kept, after the rewritten text.
        base_body, songs = split_songs(old_body)

        def build(pic):
            body = lesson_body(section, pic, course["shape"], cases)
            return body + ("\n\n" + songs if songs else "")

        new_body = build(picture)

        if args.show == index:
            print(f"--- lesson {index}, module {module_id}\n--- now:\n{old_body}\n--- would be:\n{new_body}\n")
        if old_body.strip() == new_body.strip():
            print(f"   same {label}")
            continue
        ours = args.only == "contracts" and base_body.strip() == earlier_body(section, picture).strip()
        if not ours and not still_the_import(base_body, own_tokens):
            print(f"   SKIP {label}: the body has been edited since the import; left alone")
            skipped += 1
            continue
        if not picture and sha and args.apply and args.upload_art:
            print(f"   uploading {name} ({migrate.human(file.stat().st_size)}) ...", flush=True)
            media = wp.upload(module_id, file)
            state[f"{args.wp}|{sha}"] = {"id": media["id"], "token": media["token"]}
            state_path.write_text(json.dumps(state, indent=2))
            picture = media["token"]
            new_body = build(picture)
        elif not picture and name:
            why = "it would be uploaded with --upload-art" if sha else "the file is not in the repo"
            print(f"   note {label}: picture {name} is not in WordPress yet ({why}); the lesson is written without it")

        if args.apply:
            backup.setdefault(str(module_id), old_body)
            backup_path.write_text(json.dumps(backup, indent=2))
            wp.patch(f"/platform-cle/v1/authoring/nodes/{module_id}", {"body": new_body})
            print(f"   wrote {label} (module {module_id})" + (" (study songs kept)" if songs else ""))
        else:
            print(f"   would write {label} (module {module_id}, {len(new_body)} characters)" + (" (study songs kept)" if songs else ""))
        written += 1

    print(f"\n{'Wrote' if args.apply else 'Would write'} {written} lesson(s); {skipped} skipped.")
    if args.apply:
        print(f"Old bodies are saved in {backup_path}.")
    else:
        print("Nothing was written. Add --apply to do it.")


if __name__ == "__main__":
    main()
