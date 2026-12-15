### 2026.12.15d
- Hardening after a security review: folder and file labels baked into an image, or disagreeing containers, are ignored, files must resolve under /mnt or Compose Manager's folder (symlinks followed), git is never run from a repository above the stack, backups keyed by full path, safer apply lock.
- Compose Manager custom env path honoured. Services in profiles are listed.
- Editor: a failed load no longer locks it; Apply refuses while other tabs have unsaved edits.

### 2026.12.15a
- Reload button; git state refreshes after a save.

### 2026.12.15
- First release: Edit Stack in the Docker tab and Dashboard container menus for every Docker Compose container.
- Tabs for compose files, .env, env_file files and Dockerfiles; Ace editor.
- Save validates compose and .env changes with docker compose config, keeps a backup, refuses a file changed on disk since it was opened.
- Save & Apply runs docker compose up -d (Save & Rebuild adds --build) with live output.
- Git state for files in a checkout; .stack-edit-readonly marks deployed copies read-only.
