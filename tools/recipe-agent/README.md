# The Milly recipe agent

A Claude skill that turns a recipe into a **recipe file** for the meal planner. Give
it a recipe web page, a YouTube cooking video, pasted text or a photo of a recipe
card, and it writes one `.json` file per dinner. You upload that on the planner's
**Recipes** page, under **Upload a recipe file**.

The agent and the planner never talk to each other. The agent doesn't need the
planner running, and the planner doesn't know the agent exists. This folder is
everything the agent needs: copy it into your Claude and nothing else from the
repository comes with it.

## What's in the folder

| Path | What it is |
|---|---|
| `SKILL.md` | What Claude reads: how to fetch each kind of input, write the file and check it. |
| `reference/rules.md` | The rules for a good file: names, units, guessed amounts, how to cook it, how healthy it is, what is left to you. |
| `reference/recipe-file.schema.json` | The file format, a copy of the planner's own. |
| `reference/ingredient-names.md` | One name per common ingredient ("Tomato paste", never "Tomato purée"), so the grocery list adds them up across recipes. |
| `bulk-packs.md` | **Yours to edit.** The bulk packs you keep. The agent only tags a recipe with these. |
| `scripts/youtube_source.py` | Fetches a video's description and transcript. |
| `scripts/check_recipe.py` | Checks a file the way the upload will. |
| `examples/` | Five files it wrote from real recipes, and what each was made from. |

## What it needs

- **Python 3** to run the two scripts. Claude's own code sandbox has it, and so do
  most Macs and Linux machines.
- **`yt-dlp`**, for YouTube only: `brew install yt-dlp`, or `pipx install yt-dlp`, or
  `pip install yt-dlp`. Without it the agent asks you to paste the video's
  description and transcript instead (on YouTube: **...more** under the video, then
  **Show transcript**).
- Nothing else: no API key, no account, no connection to the planner.

## Install it

Pick the Claude you use. These steps were written from Claude's documentation, not
tried in the household's own Claude. If a menu has moved, look for **Skills**.

### Claude Code (the terminal app)

Copy the folder into your personal skills, under the skill's name:

```sh
mkdir -p ~/.claude/skills
cp -R tools/recipe-agent ~/.claude/skills/milly-recipe-agent
```

Start a new Claude Code session. It can run both scripts and fetch YouTube itself,
as long as `yt-dlp` is installed.

### Claude on the web, desktop or phone (claude.ai)

1. Make a zip of the folder:

   ```sh
   cd tools && zip -r ~/Desktop/milly-recipe-agent.zip recipe-agent
   ```

2. In Claude, open **Settings → Capabilities** and turn on **Code execution and file
   creation**. Skills need it.
3. Open **Plugins** in the sidebar, choose **Add**, then **Upload plugin**, and pick the
   zip. If your sidebar says **Customize** instead, go to **Customize → Skills**, press
   **+**, choose **Create skill**, then **Upload a skill**.
4. Make sure the skill is switched on.

These menus are as Claude's help pages describe them in December 2026.

Claude's sandbox there may not be allowed to reach YouTube. If fetching a video
fails, the agent says so and asks you to paste the description and transcript.

### A Claude project, without skills

If your Claude has no skills, make a project. Paste the block under "Instructions for
the recipe agent" in `docs/recipe-file-format.md` into its instructions (it is
`reference/rules.md` word for word). Add `reference/recipe-file.schema.json`,
`reference/ingredient-names.md` and `bulk-packs.md` to its files. It can't run the
scripts, so paste a video's description and transcript yourself.

## Update a copy you installed before

Installing again over an old copy doesn't replace it, so do this instead. Update the
planner first, so this folder is the new one.

**Claude Code.** From the planner's folder. This replaces everything except your own
`bulk-packs.md`:

```sh
rsync -a --delete --exclude bulk-packs.md tools/recipe-agent/ ~/.claude/skills/milly-recipe-agent/
```

Then start a new Claude Code session.

**Claude on the web, desktop or phone.**

1. In Claude, open your skills and click **milly-recipe-agent**. If you added packs to its
   `bulk-packs.md`, press **…** and **Download** first, and copy those lines into
   `tools/recipe-agent/bulk-packs.md`.
2. Press **…** next to the skill's switch, then **Delete**.
3. Make a new zip and upload it, as under "Install it":

   ```sh
   rm -f ~/Desktop/milly-recipe-agent.zip
   cd tools && zip -r ~/Desktop/milly-recipe-agent.zip recipe-agent
   ```

**A Claude project.** Paste the block from `docs/recipe-file-format.md` over the old one,
and replace `recipe-file.schema.json` in its files.

To check that it worked, ask for a recipe in a new chat. The file should have
`"healthiness"` and `"cook_steps"`, and Claude should say how it rated the dish.

## Use it

Ask in plain words:

> Make a Milly recipe file from https://www.bonappetit.com/recipe/carlas-tomato-soup

> Turn this video into recipe files: https://www.youtube.com/watch?v=_f4ArgoSmoM

> Here's Nana's shepherd's pie, make it a recipe file: *(paste the text)*

You get back one file per dinner, each checked, and a line on what it guessed, how
healthy it rated the dish and why, and what it left for you. Then:

1. Save each file (or download it), and on the planner open **Recipes → Upload a
   recipe file**, choose it and press **Upload recipe**.
2. The recipe opens in its editor with what the agent couldn't know marked: who
   cooks it, the kid off-ramp, a guessed amount, sometimes the effort. Fill them in
   and **Save the recipe**. Until you do, the planner won't pick it.
3. If the upload refuses a file, it lists each problem by its field. Paste those
   lines back to the agent and it will fix exactly those.

## Keep it up to date

- **Your bulk packs.** When you start keeping a new pack on **Recipes → Bulk
  ingredients**, add its name to `bulk-packs.md` in your installed copy too.
- **The planner's format.** When the planner's recipe file format changes, this
  folder changes in the same commit (the planner's tests fail otherwise). After
  updating the planner, replace the installed skill too (see "Update a copy you
  installed before"). A file from an old agent still uploads, because the format only grows.
- **Ingredient names.** If two recipes call one thing by two names, add the second
  name under "Other names" in `reference/ingredient-names.md`, here in the
  repository, so every copy learns it.
