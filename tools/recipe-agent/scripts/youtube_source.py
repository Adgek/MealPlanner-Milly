#!/usr/bin/env python3
"""Fetch what a recipe video says, as text: its title, description and transcript.

Claude can't watch a video, so the recipe agent reads this instead. It needs
yt-dlp (https://github.com/yt-dlp/yt-dlp) on the PATH, and nothing else: no
API key, no download of the video itself.

    python3 scripts/youtube_source.py "https://www.youtube.com/watch?v=..."

It prints, in this order:

  1. the title, channel, length and canonical URL (use that URL as the source);
  2. the description, in full, because many cooks list the ingredients there;
  3. the links in the description that look like a written recipe;
  4. the chapters, if the video has them (a video with several recipes often does);
  5. the transcript, as plain text with a timestamp every 30 seconds or so.

The transcript is YouTube's captions: the creator's own when there are any,
otherwise the automatic ones, which mishear words ("cumin" as "coming").
Exit code 2 means yt-dlp is missing, 3 that the video could not be read.
"""

from __future__ import annotations

import html
import json
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

RECIPE_LINK_HINTS = ("recipe", "post", "blog", "food", "cook", "kitchen")
NOT_RECIPE_HOSTS = (
    "instagram.com", "tiktok.com", "twitter.com", "x.com", "facebook.com",
    "discord.gg", "reddit.com", "patreon.com", "amzn.to", "amazon.", "bit.ly",
    "spotify.com", "youtube.com", "youtu.be",
)


def fail(code: int, message: str) -> None:
    print(message, file=sys.stderr)
    sys.exit(code)


def run_yt_dlp(url: str, work: Path, languages: str) -> subprocess.CompletedProcess:
    return subprocess.run(
        [
            "yt-dlp", "--skip-download", "--no-playlist", "--no-warnings", "--no-update",
            "--write-info-json", "--write-subs", "--write-auto-subs",
            "--sub-langs", languages, "--sub-format", "vtt",
            "-o", str(work / "video.%(ext)s"), url,
        ],
        capture_output=True, text=True,
    )


def fetch(url: str, work: Path) -> tuple[dict, Path | None, bool]:
    """The video's metadata, its best captions, and whether those are the creator's own."""
    result = run_yt_dlp(url, work, "en,en-orig,en-US,en-GB")
    info_path = work / "video.info.json"
    if not info_path.exists():
        fail(3, "yt-dlp could not read that video:\n" + (result.stderr.strip() or result.stdout.strip()))
    info = json.loads(info_path.read_text(encoding="utf-8"))

    captions = sorted(work.glob("video*.vtt"))
    if not captions and info.get("language"):
        # No English captions: take the ones in the language the video is spoken in.
        language = info["language"]
        run_yt_dlp(url, work, f"{language},{language}-orig")
        captions = sorted(work.glob("video*.vtt"))
    if not captions:
        return info, None, False

    # Captions the creator wrote beat YouTube's automatic ones, which mishear words.
    own = set((info.get("subtitles") or {}).keys())
    for path in captions:
        if path.name.split(".")[-2] in own:
            return info, path, True
    return info, captions[0], False


def transcript(vtt: Path) -> list[tuple[int, str]]:
    """Plain lines with their start second, without the rolling duplicates of auto captions."""
    lines: list[tuple[int, str]] = []
    seen_tail = ""
    start = 0
    for block in re.split(r"\n\s*\n", vtt.read_text(encoding="utf-8")):
        timing = re.search(r"(\d+):(\d{2}):(\d{2})\.\d+\s+-->", block)
        if not timing:
            continue
        start = int(timing.group(1)) * 3600 + int(timing.group(2)) * 60 + int(timing.group(3))
        text_lines = block.split("\n")[1:]
        for raw in text_lines:
            text = re.sub(r"<[^>]+>", "", raw)
            text = html.unescape(text).strip()
            if not text or "-->" in raw:
                continue
            # Automatic captions repeat the previous line before the new one.
            if text == seen_tail or (lines and lines[-1][1] == text):
                continue
            lines.append((start, text))
            seen_tail = text
    return lines


def clock(seconds: int) -> str:
    return f"{seconds // 60}:{seconds % 60:02d}"


def recipe_links(description: str) -> list[str]:
    links = re.findall(r"https?://[^\s)>\]]+", description)
    wanted = []
    for link in links:
        lowered = link.lower()
        if any(host in lowered for host in NOT_RECIPE_HOSTS):
            continue
        if any(hint in lowered for hint in RECIPE_LINK_HINTS):
            wanted.append(link)
    return wanted


def main() -> None:
    if len(sys.argv) != 2:
        fail(1, "Usage: python3 youtube_source.py <YouTube URL>")
    if shutil.which("yt-dlp") is None:
        fail(2, "yt-dlp is not installed. Install it (e.g. `brew install yt-dlp`, `pipx install yt-dlp` "
                "or `pip install yt-dlp`), or paste the video's description and transcript instead.")

    with tempfile.TemporaryDirectory() as tmp:
        info, vtt, own = fetch(sys.argv[1], Path(tmp))
        lines = transcript(vtt) if vtt else []
    caption_kind = "the creator's captions" if own else "YouTube's automatic captions: words can be misheard"

    video_id = info.get("id", "")
    url = f"https://www.youtube.com/watch?v={video_id}" if video_id else sys.argv[1]
    description = info.get("description") or ""
    seconds = int(info.get("duration") or 0)

    print("# Video")
    print(f"Title:   {info.get('title', '')}")
    print(f"Channel: {info.get('channel') or info.get('uploader') or ''}")
    print(f"Length:  {clock(seconds)}")
    print(f"Source:  YouTube: {url}")
    print()
    print("# Description (read this first: ingredient lists are often here)")
    print(description.strip() or "(no description)")
    print()
    links = recipe_links(description)
    print("# Links in the description that may be the written recipe")
    print("\n".join(links) if links else "(none)")
    print()
    chapters = info.get("chapters") or []
    if chapters:
        print("# Chapters")
        for chapter in chapters:
            print(f"{clock(int(chapter.get('start_time', 0)))}  {chapter.get('title', '')}")
        print()
    print(f"# Transcript ({caption_kind})")
    if not lines:
        print("(this video has no captions: ask for the ingredient list, or use the written recipe)")
        return
    paragraph: list[str] = []
    paragraph_start = lines[0][0]
    for start, text in lines:
        if start - paragraph_start >= 30 and paragraph:
            print(f"[{clock(paragraph_start)}] " + " ".join(paragraph))
            paragraph, paragraph_start = [], start
        paragraph.append(text)
    if paragraph:
        print(f"[{clock(paragraph_start)}] " + " ".join(paragraph))


if __name__ == "__main__":
    main()
