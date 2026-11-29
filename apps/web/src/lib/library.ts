import { education, educationHref, freeCourses } from "@/components/castle/education";
import type { Swatch } from "@/lib/colours";
import { retiredRooms, studyPrograms } from "@/lib/study-courses";
import type { LibraryProgram } from "@/lib/types";

/** The programme whose next live session is soonest and still ahead, or undefined. */
export function soonestLive<T extends { next_live: string }>(programs: T[]): T | undefined {
  const now = Date.now();

  return programs
    .filter((program) => program.next_live && Date.parse(program.next_live) >= now)
    .sort((a, b) => Date.parse(a.next_live) - Date.parse(b.next_live))[0];
}

/**
 * The courses that are still code, as Library cards: the nine law-school rooms and
 * Immigration 101. They sit beside the WordPress programmes so the Library has one
 * list, one search and one set of filters. They go when Phase 3 and 4 move them to
 * WordPress; until then each carries its own address.
 *
 * Their ids are negative so they can never meet a WordPress id.
 */
/**
 * Cover pictures for the code courses, by the course's path. Illustrated in the
 * Armory style and kept in public/castle/covers. A course without one shows the
 * plain cover. (Course art in course-assets is not used: it is behind the course's
 * login, and these are shown to everyone.)
 */
const covers: Record<string, string> = {
  "/what-like-its-hard/contracts": "/castle/covers/contracts.webp",
  "/immigration-101": "/castle/covers/immigration-101.webp",
};

/**
 * The plain cover's colour for each course, taken from the mood of its room, so
 * the Library is not one block of the same blue while the pictures are missing.
 * Uses the builder's own swatches; a course with a picture ignores it.
 */
const colours: Record<string, Swatch> = {
  "/what-like-its-hard/business-associations": "amber-strong",
  "/what-like-its-hard/criminal-procedure": "cobalt-strong",
  "/what-like-its-hard/evidence": "indigo-strong",
  "/what-like-its-hard/professional-responsibility": "plum-strong",
  "/what-like-its-hard/property": "olive-strong",
  "/what-like-its-hard/criminal-law": "teal-strong",
  "/what-like-its-hard/contracts": "rust-strong",
  "/what-like-its-hard/torts": "cyan-strong",
  "/what-like-its-hard/civil-procedure": "rose-strong",
  "/immigration-101": "emerald-strong",
};

export function codeCourses(): LibraryProgram[] {
  const courses = education.filter(
    (item) => item.group === "Doctrinal courses" || freeCourses.includes(item.path)
  );

  return courses.map((item, index) => {
    const free = freeCourses.includes(item.path);

    return {
      id: -(index + 1),
      title: item.title,
      excerpt: item.description,
      format: "series",
      color: colours[item.path] ?? null,
      cover: covers[item.path] ?? null,
      topics: [free ? "Immigration" : "Law school"],
      credits: [],
      units: 0,
      modules: 0,
      next_live: "",
      access: { min_rank: 0, plan: null, sold_alone: false, price: "" },
      href: educationHref(item.path),
      free,
      note: free ? "Interactive course" : "Interactive course room",
    } as LibraryProgram;
  });
}

/** The WordPress programme each code course has become: id -> the code course's path. */
const programmeOf: Record<number, string> = {
  ...Object.fromEntries(Object.entries(studyPrograms).map(([subject, id]) => [id, `/what-like-its-hard/${subject}`])),
  163: "/immigration-101",
};

/**
 * Everything the Library lists: the published programmes, plus the code courses
 * that are not in WordPress yet. A course that has a published programme is
 * listed once, as the programme, and takes the picture, colour and Free mark the
 * code card had, so moving a course to WordPress does not list it twice.
 */
export function libraryPrograms(published: LibraryProgram[]): LibraryProgram[] {
  const moved = new Set<string>();
  const programs = published.map((program) => {
    const path = programmeOf[program.id];
    if (!path) return program;
    moved.add(path);
    return {
      ...program,
      cover: program.cover ?? covers[path] ?? null,
      color: program.color ?? colours[path] ?? null,
      free: freeCourses.includes(path) || program.free,
    } as LibraryProgram;
  });

  // A retired room has no card of its own: its course is the programme.
  const retired = (path: string) => retiredRooms.has(path.replace("/what-like-its-hard/", ""));

  return [...programs, ...codeCourses().filter((course) => !moved.has(pathOf(course)) && !retired(pathOf(course)))];
}

/** A code course's path, from its address ("/study/x" is "/what-like-its-hard/x"). */
function pathOf(course: LibraryProgram): string {
  const href = course.href ?? "";
  return href.startsWith("/study/") ? href.replace("/study/", "/what-like-its-hard/") : education.find((item) => educationHref(item.path) === href)?.path ?? href;
}
