"use client";

import { useState } from "react";

import { Button } from "@pcle/ui/components/button";
import { Card, CardContent } from "@pcle/ui/components/card";

import { decodeEntities } from "@/lib/html";
import type { QuizStudy as Study } from "@/lib/types";

type Question = Study["questions"][number];

/** The right answers, as text. A question can have more than one. */
function correctChoices(question: Question) {
  return question.choices.filter((choice) => choice.correct);
}

/** One question with its answer showing: the correct choice is named, not only coloured. */
function Answer({ question }: { question: Question }) {
  return (
    <div className="space-y-3">
      <p className="text-lg font-medium text-zinc-950">{decodeEntities(question.prompt)}</p>
      <ul className="space-y-2">
        {question.choices.map((choice) => (
          <li
            key={choice.key}
            className={
              choice.correct
                ? "rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-emerald-950"
                : "rounded-lg border border-zinc-200 px-3 py-2 text-zinc-700"
            }
          >
            {choice.correct && <span className="mr-2 font-semibold">Correct answer:</span>}
            {decodeEntities(choice.text)}
          </li>
        ))}
      </ul>
      {question.feedback && (
        <p className="text-sm leading-relaxed text-zinc-700">
          <span className="font-semibold">Why. </span>
          {decodeEntities(question.feedback)}
        </p>
      )}
    </div>
  );
}

/** One card at a time: the question first, the answer when asked. */
function Flashcards({ questions }: { questions: Question[] }) {
  const [index, setIndex] = useState(0);
  const [shown, setShown] = useState(false);
  const question = questions[index];

  const go = (to: number) => {
    setIndex((to + questions.length) % questions.length);
    setShown(false);
  };

  return (
    <div className="space-y-4">
      <p className="text-sm text-zinc-500" aria-live="polite">
        Card {index + 1} of {questions.length}
      </p>

      <Card className="p-6">
        <CardContent className="p-0">
          {shown ? (
            <Answer question={question} />
          ) : (
            <div className="space-y-3">
              <p className="text-lg font-medium text-zinc-950">{decodeEntities(question.prompt)}</p>
              {question.help && <p className="text-sm text-zinc-600">{decodeEntities(question.help)}</p>}
              <p className="text-sm text-zinc-500">
                {correctChoices(question).length > 1 ? "More than one answer is correct." : "Think of your answer first."}
              </p>
            </div>
          )}
        </CardContent>
      </Card>

      <div className="flex flex-wrap gap-2">
        <Button type="button" variant="outline" onClick={() => go(index - 1)}>
          Previous
        </Button>
        <Button type="button" onClick={() => setShown((value) => !value)}>
          {shown ? "Hide the answer" : "Show the answer"}
        </Button>
        <Button type="button" variant="outline" onClick={() => go(index + 1)}>
          Next
        </Button>
      </div>
    </div>
  );
}

/**
 * Study mode for a quiz an author opened for it: flashcards, or every question with its
 * answer showing. It writes nothing and counts for nothing; the quiz above is the one
 * that is marked and recorded.
 */
export default function QuizStudy({ study }: { study: Study }) {
  const [mode, setMode] = useState<"cards" | "list">("cards");

  if (study.questions.length === 0) {
    return null;
  }

  return (
    <details className="mt-10 rounded-xl border border-zinc-200 bg-white p-5">
      <summary className="cursor-pointer text-lg font-semibold text-zinc-950">
        Study with the answers
      </summary>

      <p className="mt-2 text-sm text-zinc-600">
        For practice only. Nothing here is marked or recorded.
      </p>

      <div className="mt-4 flex gap-2" role="group" aria-label="How to study">
        <Button type="button" variant={mode === "cards" ? "default" : "outline"} onClick={() => setMode("cards")}>
          Flashcards
        </Button>
        <Button type="button" variant={mode === "list" ? "default" : "outline"} onClick={() => setMode("list")}>
          All answers
        </Button>
      </div>

      <div className="mt-5">
        {mode === "cards" ? (
          <Flashcards questions={study.questions} />
        ) : (
          <ol className="space-y-8">
            {study.questions.map((question) => (
              <li key={question.key}>
                <Answer question={question} />
              </li>
            ))}
          </ol>
        )}
      </div>
    </details>
  );
}
