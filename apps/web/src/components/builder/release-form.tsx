import { Button } from "@pcle/ui/components/button";
import { Card } from "@pcle/ui/components/card";
import { Input } from "@pcle/ui/components/input";

import { setReleaseAction } from "@/app/actions/authoring";
import ActionForm from "@/components/builder/action-form";
import { releaseLabel } from "@/lib/sessions";

/**
 * When a unit or module opens.
 *
 * Until that moment participants see its title and the date, marked "Coming
 * soon", and nothing else. Staff always see it whole, in preview. Scheduling
 * publishes the item; the date is what holds it back.
 */
export default function ReleaseForm({
  nodeId,
  releaseAt,
  published,
}: {
  nodeId: number;
  /** ISO 8601 in the site's timezone when held, "" otherwise. */
  releaseAt: string;
  /** Whether it is published already (a draft stays hidden until published). */
  published: boolean;
}) {
  // ISO "2027-04-12T09:00:00-05:00" -> the input's "2027-04-12T09:00".
  const value = releaseAt ? releaseAt.slice(0, 16) : "";

  return (
    <Card className="mt-6 p-6">
      <h2 className="text-lg font-semibold text-zinc-950">Release date</h2>
      <p className="mt-1 text-sm text-zinc-500">
        {releaseAt
          ? `Held until ${releaseLabel(releaseAt)}. Participants see “Coming soon” until then.`
          : published
            ? "Optional. Choose a date and it is held until then; participants see “Coming soon”."
            : "Optional. Choosing a date publishes it, held until that date."}
      </p>

      <ActionForm
        key={releaseAt}
        action={setReleaseAction}
        className="mt-4 flex flex-wrap items-end gap-4"
      >
        <input type="hidden" name="id" value={nodeId} />

        <span>
          <label htmlFor="release-at" className="block text-xs font-medium text-zinc-600">
            Opens on (site timezone)
          </label>
          <Input
            id="release-at"
            type="datetime-local"
            name="release_at"
            defaultValue={value}
            className="mt-1"
          />
        </span>

        <span className="flex flex-wrap gap-2">
          <Button type="submit" name="intent" value="save">
            {releaseAt ? "Change date" : "Hold until this date"}
          </Button>
          {releaseAt && (
            <Button type="submit" name="intent" value="open" variant="outline">
              Open now
            </Button>
          )}
        </span>
      </ActionForm>
    </Card>
  );
}
