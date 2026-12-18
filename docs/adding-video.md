# Adding a video to a module

For the curriculum coordinators. No code, no help needed. About five minutes per video.

## The idea

The Armory does not store video. A video lives at a video host (YouTube, Vimeo or
Google Drive), and the module shows the host's player. That has two consequences:

- **Captions are switched on at the host.** The Armory shows whatever captions the
  host has. It cannot add them.
- **A transcript is written in the Armory**, in the module, and shown under the
  video. It is the text for anyone who cannot watch, and the builder will remind you
  while it is missing.

## Steps

1. **Upload the recording to the host**, and turn captions on there. Both YouTube
   and Vimeo can generate captions automatically; read them through once, because
   automatic captions get legal terms wrong.
2. **Set who can watch.**
   - YouTube: choose **Unlisted** (anyone with the link). **Private** will not play.
   - Vimeo: **Hide from Vimeo** or **Unlisted** works. If you limit where the video
     can be embedded, allow `armory.thepen-and-swordkc.org`.
   - Google Drive: share the file as **Anyone with the link**. Otherwise subscribers
     see a "request access" screen inside the player. Drive captions only appear if
     the file has them.
3. **Open the module in the builder** (Build → the programme → click the module).
4. In the body, click the **video icon** (Video or embed) and paste the video's
   address, or type `@ ` followed by the address on a line of its own:
   `@ https://www.youtube.com/watch?v=...`
5. Write what the viewer should know before watching, around it.
6. In **Transcript**, paste the words spoken and click **Save transcript**. A blank
   line starts a new paragraph.
7. **Preview as a participant** (the Preview button on the programme page). Check
   that the video plays, the captions button is there, and the transcript fold
   opens under the lesson.
8. Publish. Optionally, **Release date** holds it until a date: subscribers see
   "Coming soon".

## If something is wrong

| What you see | Why | Fix |
|---|---|---|
| A grey box or the link as text | The address is not one the Armory recognises as a video | Use the video's own page address, not a short link or a playlist |
| "Request access" or "Sign in" inside the player | The video is private or the Drive file is not shared | Set it to Unlisted or Anyone with the link |
| Player says the video is unavailable | The host restricts where it can play | Allow the Armory's address in the host's embed settings |
| The programme page says "1 video has no transcript" | The module has a video and no transcript | Write one in the module |

## What is not checked

The Armory cannot see whether a video has captions, whether they are accurate, or
whether the host is still serving it. Checking those is part of loading it.
