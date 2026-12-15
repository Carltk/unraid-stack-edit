// Build stack.edit.plg: one self-contained Unraid plugin file with every source file inline.
// Usage: bun build.ts [version]   (default: today's date as YYYY.MM.DD)
// The .plg at the repo root is what Unraid installs and checks for updates (pluginURL), so a
// release is: bump the version, add a CHANGES.md entry, build, commit, push.
import { readdirSync, statSync, readFileSync, writeFileSync } from "node:fs";
import { join, relative } from "node:path";

const NAME = "stack.edit";
const REPO = "Carltk/unraid-stack-edit";
const root = import.meta.dir;
const src = join(root, "src");
const version = process.argv[2] ?? new Date().toISOString().slice(0, 10).replaceAll("-", ".");
const changes = readFileSync(join(root, "CHANGES.md"), "utf8").trim();

function walk(dir: string): string[] {
  return readdirSync(dir).flatMap(n => {
    const p = join(dir, n);
    return statSync(p).isDirectory() ? walk(p) : [p];
  });
}

const files = walk(src).sort().map(p => {
  const body = readFileSync(p, "utf8");
  if (body.includes("]]>")) throw new Error(`${p} contains "]]>", which cannot sit inside CDATA`);
  const dest = `/usr/local/emhttp/plugins/&name;/${relative(src, p).replaceAll("\\", "/")}`;
  return `<FILE Name="${dest}">\n<INLINE><![CDATA[${body}]]></INLINE>\n</FILE>`;
});

const plg = `<?xml version='1.0' standalone='yes'?>
<!DOCTYPE PLUGIN [
<!ENTITY name    "${NAME}">
<!ENTITY author  "Carltk">
<!ENTITY version "${version}">
<!ENTITY github  "${REPO}">
<!ENTITY pluginURL "https://raw.githubusercontent.com/&github;/main/&name;.plg">
]>
<!-- Stack Edit: "Edit Stack" in the Docker container menu for every Docker Compose container.
     Edits the stack's compose files, .env, env_file files and Dockerfiles in place, validated by
     docker compose before saving, with backups in /boot/config/plugins/&name;/backups.
     Patches no Unraid file: it wraps the menu function at runtime. Built by build.ts. -->
<PLUGIN name="&name;" author="&author;" version="&version;" min="7.0.0" icon="pencil-square-o"
        pluginURL="&pluginURL;" support="https://github.com/&github;/issues" launch="Docker">

<CHANGES>
${changes.replaceAll("&", "&amp;").replaceAll("<", "&lt;")}
</CHANGES>

<FILE Run="/bin/bash">
<INLINE>
# Clear the previous version's files so a removed file does not linger.
rm -rf /usr/local/emhttp/plugins/&name;
mkdir -p /usr/local/emhttp/plugins/&name; /boot/config/plugins/&name;/backups
</INLINE>
</FILE>

${files.join("\n\n")}

<FILE Run="/bin/bash">
<INLINE>
chmod -R go-w /usr/local/emhttp/plugins/&name;
echo "Stack Edit &version; installed: right-click a compose container on the Docker tab for Edit Stack."
</INLINE>
</FILE>

<FILE Run="/bin/bash" Method="remove">
<INLINE>
# Backups in /boot/config/plugins/&name;/backups are kept; delete that folder to remove them too.
rm -rf /usr/local/emhttp/plugins/&name;
rm -f /boot/config/plugins/&name;.plg
echo "Stack Edit removed. Backups kept in /boot/config/plugins/&name;/backups."
</INLINE>
</FILE>

</PLUGIN>
`;

writeFileSync(join(root, `${NAME}.plg`), plg);
console.log(`${NAME}.plg ${version}: ${files.length} files, ${plg.length} bytes`);
