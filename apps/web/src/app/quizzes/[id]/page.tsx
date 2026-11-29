import { redirect } from "next/navigation";

import { Card, CardContent } from "@pcle/ui/components/card";

import { renderAccessError } from "@/components/access-error";
import Breadcrumbs from "@/components/breadcrumbs";
import CourseOutline from "@/components/course-outline";
import CoursePlayer from "@/components/course-player";
import PageShell from "@/components/page-shell";
import PreviewBanner from "@/components/preview-banner";
import QuizRunner from "@/components/quiz-runner";
import QuizStudy from "@/components/quiz-study";
import StepNav from "@/components/step-nav";
import WpContent from "@/components/wp-content";
import { StateBadge } from "@/components/state-badge";
import { isAuthenticated } from "@/lib/auth";
import { neighbours, outlineFor } from "@/lib/outline";
import { isPreview, keepPreview } from "@/lib/preview";
import { decodeEntities } from "@/lib/html";
import type { QuizAttempt, QuizForTaking } from "@/lib/types";
import { getModule, getQuiz, getQuizStudy } from "@/lib/wordpress";

/**
 * Past sittings.
 *
 * Shown in full rather than reduced to a best score: every attempt is kept on
 * the server, and a participant should be able to see the same history a
 * cohort report would.
 */
function Attempts({ attempts }: { attempts: QuizAttempt[] }) {
  if (attempts.length === 0) {
    return null;
  }

  return (
    <section className="mt-10">
      <h2 className="text-sm font-semibold uppercase tracking-wide text-zinc-400">
        Your attempts
      </h2>

      <ul className="mt-3 space-y-2">
        {attempts.map((attempt) => (
          <li
            key={attempt.id}
            className="flex flex-wrap items-center gap-3 border-b border-zinc-100 pb-2 text-sm"
          >
            <StateBadge state={attempt.passed ? "complete" : "failed"}>
              {attempt.passed ? "Passed" : "Not passed"}
            </StateBadge>

            <span className="text-zinc-900">
              {attempt.score} / {attempt.max_score}
            </span>

            <span className="text-zinc-500">
              {attempt.submitted_at
                ? attempt.submitted_at.slice(0, 16).replace("T", " ")
                : "date not recorded"}
            </span>
          </li>
        ))}
      </ul>
    </section>
  );
}

export default async function QuizPage({
  params,
  searchParams,
}: PageProps<"/quizzes/[id]">) {
  if (!(await isAuthenticated())) {
    redirect("/login");
  }

  const { id } = await params;
  const preview = isPreview(await searchParams);

  let quiz: QuizForTaking;

  try {
    quiz = await getQuiz(Number(id), preview);
  } catch (error) {
    return renderAccessError(error);
  }

  /*
   * The outline, and the module's quizzes to list under it. Both are
   * navigation: a quiz that loaded renders even if neither can be had.
   */
  const [program, parent, study] = await Promise.all([
    outlineFor(quiz.program?.id, preview),
    quiz.module
      ? getModule(quiz.module.id, preview).catch(() => null)
      : Promise.resolve(null),
    // Study mode is up to the author, per quiz: a refusal just means this one is not open for it.
    getQuizStudy(quiz.id).catch(() => null),
  ]);
  const { next } =
    program && quiz.module
      ? neighbours(program, quiz.module.id)
      : { next: null };

  return (
    <PageShell code="P6" wide theme="armory">
      {preview && <PreviewBanner programmeId={quiz.program?.id} />}

      <CoursePlayer
        outline={
          program && (
            <CourseOutline
              program={program}
              current={{ module: quiz.module?.id, quiz: quiz.id }}
              quizzes={parent?.quizzes ?? []}
              preview={preview}
            />
          )
        }
      >
        <Breadcrumbs
          trail={[
            { label: "My Training", href: "/my-training" },
            ...(quiz.program
              ? [
                  {
                    label: quiz.program.title,
                    href: keepPreview(`/programs/${quiz.program.id}`, preview),
                  },
                ]
              : []),
            ...(quiz.module
              ? [
                  {
                    label: quiz.module.title,
                    href: keepPreview(`/modules/${quiz.module.id}`, preview),
                  },
                ]
              : []),
            { label: quiz.title },
          ]}
        />

        <div className="mt-5 flex flex-wrap items-center gap-3">
          <h1 className="text-3xl font-semibold text-zinc-950 sm:text-4xl">
            {decodeEntities(quiz.title)}
          </h1>

          {quiz.passed && (
            <StateBadge state="complete">Passed</StateBadge>
          )}

          {quiz.required && !quiz.passed && (
            <StateBadge state="required">Required for this module</StateBadge>
          )}
        </div>

        <p className="mt-2 text-sm text-zinc-500">
          {quiz.questions.length}{" "}
          {quiz.questions.length === 1 ? "question" : "questions"} · pass mark{" "}
          {quiz.pass_mark}%
        </p>

        {quiz.content.trim() && <WpContent html={quiz.content} className="mt-6" />}

        <div className="mt-8">
          {quiz.questions.length === 0 ? (
            <Card className="p-6">
              <CardContent className="p-0">
                <p className="text-zinc-600">
                  This quiz has no questions yet. Your instructor is still
                  writing it.
                </p>
              </CardContent>
            </Card>
          ) : (
            <QuizRunner quiz={quiz} />
          )}
        </div>

        {study && <QuizStudy study={study} />}

        <Attempts attempts={quiz.attempts} />

        {program && quiz.module && (
          <StepNav
            previous={{
              href: `/modules/${quiz.module.id}`,
              title: `Back to ${quiz.module.title}`,
            }}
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
