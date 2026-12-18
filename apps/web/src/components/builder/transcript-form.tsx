import { Button } from "@pcle/ui/components/button";
import { Card } from "@pcle/ui/components/card";
import { Textarea } from "@pcle/ui/components/textarea";

import { saveTranscriptAction } from "@/app/actions/authoring";
import ActionForm from "@/components/builder/action-form";

/**
 * The written text of a module's video.
 *
 * The video itself is hosted elsewhere, so its captions are switched on there
 * (YouTube and Vimeo both have a captions setting). This is the text
 * alternative that sits beside it for anyone who cannot watch: shown to
 * participants under the video, in a "Transcript" fold.
 */
export default function TranscriptForm({
  nodeId,
  transcript,
  hasVideo,
}: {
  nodeId: number;
  transcript: string;
  hasVideo: boolean;
}) {
  return (
    <Card className="mt-6 p-6">
      <h2 className="text-lg font-semibold text-zinc-950">Transcript</h2>
      <p className="mt-1 text-sm text-zinc-500">
        {hasVideo && !transcript
          ? "This module has a video and no transcript yet. Paste the words spoken, so anyone who cannot watch can read them."
          : "The words spoken in the video, shown under it in a fold. Leave empty if there is no video."}{" "}
        Turn on captions at the video host as well; the host shows those on the video itself.
      </p>

      <ActionForm key={transcript.length} action={saveTranscriptAction} className="mt-4">
        <input type="hidden" name="id" value={nodeId} />
        <label htmlFor="transcript" className="sr-only">
          Transcript
        </label>
        <Textarea
          id="transcript"
          name="transcript"
          rows={8}
          defaultValue={transcript}
          placeholder="Paste or type the transcript. A blank line starts a new paragraph."
        />
        <Button type="submit" className="mt-3">
          Save transcript
        </Button>
      </ActionForm>
    </Card>
  );
}
