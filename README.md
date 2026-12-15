<p align="center"><img src="docs/icon.png" width="96" alt=""></p>

<h1 align="center">Stack Edit for Unraid</h1>

<p align="center"><b>Edit Stack</b> in the container menu, for every Docker Compose container.</p>

Unraid's **Edit** only exists for template containers. If you run your apps as Docker Compose stacks, changing one means a shell, or Compose Manager's compose page, which knows only the compose file and `.env` of stacks it registered. Stack Edit adds **Edit Stack** to the container menu on the Docker tab and the Dashboard, for every compose container, and opens all the files that stack actually uses in a tabbed editor.

<p align="center"><img src="docs/menu.png" width="420" alt="The container menu with Edit Stack"></p>

## What it does

- **Finds every stack.** Stacks are found from the labels Docker Compose puts on its containers, so it works for Compose Manager stacks and for stacks started by hand or by other tools.
- **Opens every file the stack uses**, one tab each: the compose files (including overrides), the env file compose interpolates from (`.env`, or Compose Manager's custom env path), each service's `env_file`, and each service's build `Dockerfile`. Services in profiles count too.
- **Won't save a broken stack.** Compose and env changes are checked with `docker compose config` before anything is written; if compose rejects it, you see its error and the file is untouched.
- **Won't overwrite someone else's change.** If the file changed on disk since you opened it, the save is refused and **Reload** shows the disk version.
- **Keeps backups.** The previous version of each file is kept under `/boot/config/plugins/stack.edit/backups/<stack>/` (the last 20 per file).
- **Applies the change.** **Save & Apply** runs `docker compose up -d`; **Save & Rebuild** adds `--build`. The output streams into the editor.
- **Knows about git.** A file inside a git checkout shows its branch and whether it has uncommitted changes.
- **Protects deployed copies.** Put a `.stack-edit-readonly` file in a folder and everything below it (outside git) opens read-only, with that file's text as the reason, for example *"deployed from the repo, edit it there"*.

![The editor](docs/editor.png)

![Save & Apply with live output](docs/apply.png)

## Install

**Plugins → Install Plugin**, paste this URL, and press **Install**:

```
https://raw.githubusercontent.com/Carltk/unraid-stack-edit/main/stack.edit.plg
```

Then right-click (or click the icon of) any compose container on the Docker tab or the Dashboard and choose **Edit Stack**. Updates show up on the Plugins page like any other plugin.

Requires Unraid 7.0 or later. Compose Manager is not required, but is supported.

To remove it, uninstall it from the Plugins page. Backups are kept; delete `/boot/config/plugins/stack.edit` to remove them too.

## Safety

The editor runs as root on your server, so it is careful about what it touches:

- **Nothing Unraid ships is modified.** The menu item is added by wrapping Unraid's menu function in the browser when the page loads. If a future Unraid renames that function, the plugin quietly does nothing.
- **Only the stack's own files.** The browser names a stack and a file; the server answers only if that file is one the stack uses. Every path is resolved through symlinks and must land under `/mnt` or Compose Manager's projects folder.
- **Labels are checked before they are trusted.** Compose labels can be set by anyone who can start a container, so stack names must be valid compose names, labels baked into an image are ignored, and a stack whose containers disagree about where it lives is refused.
- **git runs only for a repository inside the stack**, with `core.fsmonitor` and hooks turned off, so a `.git` planted higher up cannot run anything.
- **Writes are atomic and keep the file's owner and mode.** A symlinked file is written through to its target, so the link survives.
- **No shell sees your input.** Commands run as argument lists; the one background shell (for Apply) gets every word escaped.
- Requests go through Unraid's own login and CSRF check.

Backups live on the flash drive. If they include `.env` files with secrets and you back the flash up somewhere, keep that in mind.

## Limits

- It edits the files compose reads, not the files a container mounts (app config is the app's business).
- Each tab is validated and saved on its own, so a change that spans two files (renaming a variable in `.env` and the compose file) has to be saved in an order where each step is valid.
- Docker records compose file paths in a comma-separated label, so a compose path containing a comma can't be found.
- Creating, starting and stopping stacks is left to Compose Manager or the command line.

## Build

The plugin is a single `.plg` with every source file inline, generated from `src/`:

```
bun build.ts            # version defaults to today, e.g. 2026.12.15; add a letter for a second release that day
```

Bump the version, add an entry to `CHANGES.md`, build, commit and push: Unraid picks the new `stack.edit.plg` up from the `pluginURL`.

## License

[MIT](LICENSE)
