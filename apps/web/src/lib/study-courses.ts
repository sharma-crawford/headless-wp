/** Native WordPress programme IDs, assigned by the reviewed course imports. */
export const studyPrograms: Record<string, number> = {
  "business-associations": 179,
  "criminal-procedure": 221,
  evidence: 275,
  "professional-responsibility": 386,
  property: 479,
  "criminal-law": 524,
  contracts: 569,
  torts: 620,
  "civil-procedure": 671,
};

/**
 * Rooms that have been retired: their lessons, quizzes and study mode now live in WordPress and the
 * room has nothing the programme lacks, so `/study/<subject>` goes to the programme. The rest keep
 * their room for now: Contracts, Civil Procedure, Property and Business Associations for their song
 * lists (recordings that are only links to Suno), Business Associations and Evidence for their
 * interactive pieces, Professional Responsibility for its course map.
 */
export const retiredRooms: ReadonlySet<string> = new Set(["torts", "criminal-law", "criminal-procedure"]);

/** True while a course still has its room (the link "Explore the interactive course" is shown). */
export function hasRoom(subject: string | undefined): subject is string {
  return !!subject && !retiredRooms.has(subject);
}
