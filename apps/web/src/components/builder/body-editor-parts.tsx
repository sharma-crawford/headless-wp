"use client";

import { Button } from "@pcle/ui/components/button";
import {
  Tooltip,
  TooltipContent,
  TooltipTrigger,
} from "@pcle/ui/components/tooltip";
import { cn } from "@pcle/ui/lib/utils";

import type { PreservedRegion } from "@/lib/types";
import type { Attached } from "./body-upload";

/** What the two editors have in common, handed over by the one that wraps them. */
export type EditorProps = {
  id: string;
  name: string;
  /** The text to start from: the stored body, or what the other editor held. */
  seed: string;
  nodeId?: number;
  preserved: PreservedRegion[];
  rows: number;
  dropping: boolean;
  setDropping: (dropping: boolean) => void;
  uploading: boolean;
  uploadFiles: (files: File[]) => void;
  setUploadError: (message: string | null) => void;
  /** Tells the wrapper how to put a marker into this editor. */
  registerInsert: (insert: (token: string, filename: string) => void) => void;
  /** Called with the current text, so a switch of editor can carry it over. */
  onText: (text: string) => void;
  /** Button that switches editors, placed at the end of the toolbar. */
  modeSwitch: React.ReactNode;
  /** The editor found it cannot hold this text unchanged; use plain text. */
  onUnsupported?: (reason: string) => void;
};

/**
 * One toolbar button. Declared here rather than inside an editor so it is not
 * a new component type on every render.
 */
export function ToolButton({
  label,
  hint,
  onClick,
  active = false,
  disabled = false,
  children,
}: {
  label: string;
  hint: string;
  onClick: () => void;
  /** Whether the formatting applies where the cursor is. */
  active?: boolean;
  disabled?: boolean;
  children: React.ReactNode;
}) {
  return (
    <Tooltip>
      <TooltipTrigger
        render={
          <Button
            type="button"
            variant="ghost"
            size="icon-sm"
            onClick={onClick}
            aria-label={label}
            aria-pressed={active}
            disabled={disabled}
            className={cn(active && "bg-zinc-200 text-zinc-900")}
          />
        }
      >
        {children}
      </TooltipTrigger>
      <TooltipContent>
        {label} <span className="font-mono opacity-70">{hint}</span>
      </TooltipContent>
    </Tooltip>
  );
}

/** The files attached so far, whose markers are already in the body. */
export function AttachedNote({ attached }: { attached: Attached[] }) {
  if (attached.length === 0) return null;

  const one = attached.length === 1;

  return (
    <div className="mt-2 rounded-lg border border-zinc-200 bg-zinc-50 p-3">
      <p className="text-sm text-zinc-700">
        Attached to this page. The {one ? "marker" : "markers"} below{" "}
        {one ? "is" : "are"} already in the body — move {one ? "it" : "them"}{" "}
        where you want {one ? "it" : "them"}, then save.
      </p>

      <ul className="mt-2 space-y-1">
        {attached.map((item) => (
          <li key={item.token} className="text-sm text-zinc-600">
            <code className="rounded bg-white px-1 py-0.5 font-mono text-xs text-zinc-800">
              {item.token}
            </code>{" "}
            — {item.name}
          </li>
        ))}
      </ul>
    </div>
  );
}

/** Regions of the body the authored syntax cannot spell, and what they are. */
export function PreservedNote({ preserved }: { preserved: PreservedRegion[] }) {
  if (preserved.length === 0) return null;

  const one = preserved.length === 1;

  return (
    <div className="mt-2 rounded-lg border border-zinc-200 bg-zinc-50 p-3">
      <p className="text-sm text-zinc-700">
        This body has {one ? "a part" : "parts"} the builder keeps exactly as{" "}
        {one ? "it is" : "they are"}. Move the {one ? "marker" : "markers"} to
        move {one ? "it" : "them"}, or delete {one ? "it" : "them"} to remove{" "}
        {one ? "it" : "them"}. To change what {one ? "is" : "they are"} inside,
        open the page in WordPress.
      </p>

      <ul className="mt-2 space-y-1">
        {preserved.map((region) => (
          <li key={region.token} className="text-sm text-zinc-600">
            <code className="rounded bg-white px-1 py-0.5 font-mono text-xs text-zinc-800">
              {region.token}
            </code>{" "}
            — {region.label}
          </li>
        ))}
      </ul>
    </div>
  );
}
