import Link from "next/link";
import { redirect } from "next/navigation";


import { renderAccessError } from "@/components/access-error";
import Breadcrumbs from "@/components/breadcrumbs";
import CompleteToggle from "@/components/complete-toggle";
import CourseOutline from "@/components/course-outline";
import CoursePlayer from "@/components/course-player";
import StepNav from "@/components/step-nav";
import PageShell from "@/components/page-shell";
import PreviewBanner from "@/components/preview-banner";
import WpContent from "@/components/wp-content";
import { StateBadge } from "@/components/state-badge";
import { isAuthenticated } from "@/lib/auth";
import { neighbours, outlineFor } from "@/lib/outline";
import { isPreview, keepPreview } from "@/lib/preview";
import { decodeEntities } from "@/lib/html";
import { hasRoom, studyPrograms } from "@/lib/study-courses";
import type { ModuleDetail, ModuleResource, QuizSummary } from "@/lib/types";
import { getModule } from "@/lib/wordpress";

function ResourceList({
  title,
  description,
  resources,
}: {
  title: string;
  description: string;
  resources: ModuleResource[];
}) {
  if (resources.length === 0) {
    return null;
  }

  return (
    <section className="mt-10">
      <h2 className="text-xl font-semibold text-zinc-950">{title}</h2>
      <p className="mt-1 text-sm text-zinc-500">{description}</p>

      <div className="mt-4 space-y-4">
        {resources.map((resource) => (
          <article
            key={resource.id}
            className="rounded-lg border border-zinc-200 bg-white p-6"
          >
            <h3 className="text-lg font-medium text-zinc-900">
              {decodeEntities(resource.title)}
            </h3>

            <WpContent html={resource.content} className="mt-3" />
          </article>
        ))}
      </div>
    </section>
  );
}

/**
 * The module's quizzes.
 *
 * A link and a state, never the questions — a listing has no business
 * carrying anything answerable.
 */
function QuizList({
  quizzes,
  preview = false,
}: {
  quizzes: QuizSummary[];
  preview?: boolean;
}) {
  if (quizzes.length === 0) {
    return null;
  }

  return (
    <section className="mt-10">
      <h2 className="text-xl font-semibold text-zinc-950">Quizzes</h2>
      <p className="mt-1 text-sm text-zinc-500">
        Check what you have taken in before moving on.
      </p>

      <ul className="mt-4 space-y-3">
        {quizzes.map((quiz) => (
          <li key={quiz.id}>
            <Link
              href={keepPreview(`/quizzes/${quiz.id}`, preview)}
              className="flex flex-wrap items-center gap-3 rounded-lg border border-zinc-200 bg-white p-4 transition hover:border-zinc-300"
            >
              <span className="font-medium text-zinc-900">
                {decodeEntities(quiz.title)}
              </span>

              <span className="text-sm text-zinc-500">
                {quiz.questions}{" "}
                {quiz.questions === 1 ? "question" : "questions"}
              </span>

              {quiz.passed ? (
                <StateBadge state="complete" className="ml-auto">
                  Passed
                </StateBadge>
              ) : quiz.required ? (
                <StateBadge state="required" className="ml-auto" />
              ) : null}
            </Link>
          </li>
        ))}
      </ul>
    </section>
  );
}

export default async function ModulePage({
  params,
  searchParams,
}: PageProps<"/modules/[id]">) {
  if (!(await isAuthenticated())) {
    redirect("/login");
  }

  const { id } = await params;
  const preview = isPreview(await searchParams);

  let courseModule: ModuleDetail;

  try {
    courseModule = await getModule(Number(id), preview);
  } catch (error) {
    return renderAccessError(error);
  }

  const program = await outlineFor(courseModule.program?.id, preview);
  const studyEntry = Object.entries(studyPrograms).find(([, id]) => id === courseModule.program?.id)?.[0];
  const studySubject = hasRoom(studyEntry) ? studyEntry : undefined;
  // These exact wrappers are metadata emitted by the course import, not lesson prose.
  const lessonContent = studySubject
    ? courseModule.content.replace(/<section>\s*<h4>(?:Id|Source|Section|ComicSheet|ComicCell)<\/h4>[\s\S]*?<\/section>/g, "")
    : courseModule.content;
  const { previous, next } = program
    ? neighbours(program, courseModule.id)
    : { previous: null, next: null };

  return (
    <PageShell code="P4" wide>
      {preview && <PreviewBanner programmeId={courseModule.program?.id} />}

      <CoursePlayer
        outline={
          program && (
            <CourseOutline
              program={program}
              current={{ module: courseModule.id }}
              quizzes={courseModule.quizzes}
              preview={preview}
            />
          )
        }
      >
        <Breadcrumbs
          trail={[
            { label: "My Training", href: "/my-training" },
            // A webinar's programme and unit screens only lead back here.
            ...(courseModule.format === "webinar"
              ? []
              : courseModule.program
              ? [
                  {
                    label: courseModule.program.title,
                    href: keepPreview(
                      `/programs/${courseModule.program.id}`,
                      preview
                    ),
                  },
                ]
              : []),
            ...(courseModule.unit && courseModule.format !== "webinar"
              ? [
                  {
                    label: courseModule.unit.title,
                    href: keepPreview(`/units/${courseModule.unit.id}`, preview),
                  },
                ]
              : []),
            { label: courseModule.title },
          ]}
        />

        {program && courseModule.unit && (
          <p className="mt-5 text-xs font-semibold tracking-[0.14em] text-brand-600 uppercase">
            {decodeEntities(courseModule.unit.title)}
          </p>
        )}

        <h1 className="mt-1.5 text-3xl font-semibold text-zinc-950 sm:text-4xl">
          {decodeEntities(courseModule.title)}
        </h1>

        <div className="mt-6">
          {courseModule.can_mark ? (
            <CompleteToggle
              moduleId={courseModule.id}
              completed={courseModule.completed}
            />
          ) : courseModule.completed ? (
            <StateBadge state="complete">✓ Completed</StateBadge>
          ) : (
            /*
             * Said, not left blank: without it a participant looks for the
             * button they used to have and concludes something is broken.
             */
            <p className="text-sm text-zinc-500">
              Your instructor marks this module complete once you have finished
              it.
            </p>
          )}
        </div>

        {studySubject && <Link href={`/study/${studySubject}`} className="mt-6 inline-flex min-h-11 items-center rounded-lg bg-brand-600 px-5 py-2 font-semibold text-white hover:bg-brand-700">Open the interactive course →</Link>}
        <WpContent html={lessonContent} className="mt-8" />

        {courseModule.transcript && (
          <details className="mt-6 rounded-xl border border-zinc-200 bg-white">
            <summary className="cursor-pointer px-5 py-3.5 font-medium text-zinc-900">
              Transcript
            </summary>
            <div className="space-y-3 border-t border-zinc-100 px-5 py-4 text-[0.95rem] text-zinc-700">
              {courseModule.transcript.split(/\n{2,}/).map((paragraph, index) => (
                <p key={index} className="whitespace-pre-line">
                  {paragraph}
                </p>
              ))}
            </div>
          </details>
        )}

        <ResourceList
          title="Practice scenarios"
          description="Work through these before the live session."
          resources={courseModule.scenarios}
        />

        <QuizList quizzes={courseModule.quizzes} preview={preview} />

        <ResourceList
          title="Templates"
          description="Starting points you can adapt for a real filing."
          resources={courseModule.templates}
        />

        {program && (
          <StepNav
            previous={
              previous && {
                href: `/modules/${previous.module.id}`,
                title: previous.module.title,
              }
            }
            next={
              next
                ? { href: `/modules/${next.module.id}`, title: next.module.title }
                : {
                    href: `/programs/${program.id}`,
                    title: "Back to the programme overview",
                  }
            }
            preview={preview}
          />
        )}
      </CoursePlayer>
    </PageShell>
  );
}
