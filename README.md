# Stack Edit

An Unraid plugin that adds **Edit Stack** to the container menu (Docker tab and Dashboard) of every Docker Compose container: Compose Manager stacks and stacks started by hand alike. It opens the stack's files in an editor, saves them safely, and applies the change.

## What it edits

The files the stack actually uses, read from Docker's compose labels and `docker compose config`:

- every compose file (`-f`), with YAML highlighting
- `.env` in the project folder (created on first save if absent)
- each service's `env_file`
- each service's build Dockerfile

## How a save works

1. The file must be one the project uses. Any other path is refused, whatever the browser sends.
2. If the file changed on disk since it was opened, the save is refused. Reload shows the disk version.
3. Compose files and `.env` are checked with `docker compose config` against the candidate text. If compose rejects it, nothing is written and its error is shown.
4. The previous version is copied to `/boot/config/plugins/stack.edit/backups/<project>/` (the last 20 per file are kept).
5. The file is replaced through a temp file, keeping its owner and mode.

**Save & Apply** runs `docker compose up -d` and streams its output. **Save & Rebuild** adds `--build` and appears only when the stack builds an image.

## Git and read-only files

- A file inside a git work tree shows its branch and whether it has uncommitted changes.
- A file under a folder holding `.stack-edit-readonly` (outside git) opens read-only, and the marker's text is shown as the reason. Use it for deployed copies whose source lives elsewhere, so edits don't get lost on the next deploy.

## How it hooks in

Unraid builds a container's menu on click with `addDockerContainerContext()`. The plugin wraps that function at runtime and adds one item for containers that belong to a compose project. No Unraid file is modified, and if the function ever disappears the plugin does nothing. The API (`include/api.php`) is POST-only behind Unraid's login and CSRF token, and runs every command as an argument list with no shell.

## Build and install

```
bun build.ts            # writes dist/stack.edit.plg, version = today's date
bun build.ts 2026.12.15a  # explicit version; Unraid will not reinstall the same version
```

Copy `dist/stack.edit.plg` to the server, then `plugin install /path/stack.edit.plg`. Remove with `plugin remove stack.edit.plg` (backups are kept). Requires Unraid 7.0+.
