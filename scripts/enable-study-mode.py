#!/usr/bin/env python3
"""Opens the law-school courses' practice quizzes for study mode.

Study mode (flashcards, and every question with its answer showing) is off for a quiz until an
author turns it on, quiz by quiz. The nine imported courses have about 190 practice quizzes, so
this turns it on for them in one go.

SAFE BY DEFAULT. Without --apply it only reads WordPress and prints what it would change.

  * It never touches a quiz that gates completion: showing the key of a quiz that counts defeats it
    (the plugin refuses it anyway).
  * It changes one setting, `study_mode`, and nothing else.
  * It is safe to run again, and --off turns it back off for the same quizzes.

The password is read from WP_PASSWORD, never from the command line.

  WP_PASSWORD=... python3 scripts/enable-study-mode.py --wp https://platform.example.org --user someone
"""
import argparse
import importlib.util
import os
import sys
import urllib.parse
from pathlib import Path

_spec = importlib.util.spec_from_file_location("migrate", Path(__file__).resolve().parent / "migrate-course-media.py")
migrate = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(migrate)


def quizzes(node):
    """Every quiz under a programme's tree."""
    found = []
    for child in node.get("children") or []:
        if child.get("type") == "pcle_quiz":
            found.append(child)
        found += quizzes(child)
    return found


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--wp", required=True)
    parser.add_argument("--user", required=True)
    parser.add_argument("--only", choices=sorted(migrate.PROGRAMS), action="append", help="One course (repeatable). Default: all nine.")
    parser.add_argument("--program", action="append", default=[], metavar="SUBJECT=ID", help="Override a programme id.")
    parser.add_argument("--off", action="store_true", help="Turn study mode back off instead of on.")
    parser.add_argument("--apply", action="store_true", help="Actually write. Without it, nothing is written.")
    args = parser.parse_args()

    password = os.environ.get("WP_PASSWORD")
    if not password:
        sys.exit("Set WP_PASSWORD in the environment.")
    host = urllib.parse.urlparse(args.wp)
    if host.scheme != "https" and host.hostname not in ("localhost", "127.0.0.1"):
        sys.exit("Refusing to send a password over plain http to " + args.wp)

    programs = dict(migrate.PROGRAMS)
    for override in args.program:
        subject, _, id_ = override.partition("=")
        programs[subject] = int(id_)

    want = not args.off
    wp = migrate.WordPress(args.wp, args.user, password)
    print(("APPLYING to " if args.apply else "DRY RUN against ") + args.wp + "\n")
    changed = 0

    for subject in args.only or sorted(programs):
        program_id = programs[subject]
        tree = wp.get(f"/platform-cle/v1/authoring/programs/{program_id}/tree")
        found = quizzes(tree)
        gated = [quiz for quiz in found if quiz.get("gates_completion")]
        todo = [quiz for quiz in found if not quiz.get("gates_completion") and bool(quiz.get("study_mode")) != want]
        print(f"== {subject} (programme {program_id}): {len(found)} quizzes, {len(todo)} to change, {len(gated)} gate completion (left alone)")
        for quiz in todo:
            if args.apply:
                wp.patch(f"/platform-cle/v1/authoring/nodes/{quiz['id']}", {"study_mode": want})
        changed += len(todo)

    print(f"\n{'Changed' if args.apply else 'Would change'} {changed} quiz(zes) to study mode {'on' if want else 'off'}.")
    if not args.apply:
        print("Nothing was written. Add --apply to do it.")


if __name__ == "__main__":
    main()
