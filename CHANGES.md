### 2026.12.15f
- First public release.
- Edit Stack in the Docker tab and Dashboard container menus for every Docker Compose container, registered with Compose Manager or not.
- Tabs for compose files, the env file, each service's env_file and build Dockerfile (services in profiles included); Ace editor.
- Saves are limited to the stack's own files under /mnt or Compose Manager's folder, validated with docker compose config, refused if the file changed on disk, backed up, and written atomically keeping owner and mode.
- Save & Apply runs docker compose up -d (Save & Rebuild adds --build) and streams the output.
- Git state for files in a checkout inside the stack; .stack-edit-readonly marks deployed copies read-only.
- Compose Manager's custom env file path is honoured.
