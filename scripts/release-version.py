import json
import os
from pathlib import Path
import re
import subprocess

ROOT = Path(__file__).resolve().parents[1]
VERSION = r"(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)"


def field(text, key):
    match = re.search(rf"^{key}:\s*({VERSION})\s*$", text, re.M)
    if not match:
        raise SystemExit(f"Ungültige Versionsangabe im Feld {key}")
    return match[1]


def check():
    manifest = ROOT / "plugin/plugin.yml"
    version = field(manifest.read_text(), "version")
    package = json.loads((ROOT / "cloud/package.json").read_text())
    lock = json.loads((ROOT / "cloud/package-lock.json").read_text())
    config = field((ROOT / "plugin/resources/config.yml").read_text(), "project-version")
    if any(v != version for v in (package["version"], lock["version"], lock["packages"][""]["version"], config)):
        raise SystemExit("Manifest, Konfiguration und Worker müssen dieselbe Version tragen")
    changelog = (ROOT / "CHANGELOG.md").read_text()
    escaped = re.escape(version)
    rows = [line.strip().strip("|").split("|", 2) for line in changelog.splitlines() if line.lstrip().startswith("|")]
    notes = [row[2].strip() for row in rows if len(row) == 3 and row[1].strip() == version and row[2].strip()]
    if not notes:
        raise SystemExit("Im Changelog fehlt ein Eintrag für " + version)
    compatibility = (ROOT / "COMPATIBILITY.md").read_text()
    if not re.search(rf"(?<![.\d]){escaped}(?![.\d])", compatibility):
        raise SystemExit("In der Kompatibilitätsmatrix fehlt " + version)
    ref = os.getenv("GITHUB_REF", "")
    release = False
    if ref.startswith("refs/tags/"):
        if ref != "refs/tags/v" + version:
            raise SystemExit("Tag und Pluginversion stimmen nicht überein")
        release = True
    elif ref == "refs/heads/main" and os.getenv("GITHUB_EVENT_NAME") == "push":
        before = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text())["before"]
        if not re.fullmatch(r"[0-9a-f]{40}", before):
            raise SystemExit("Ungültiger Ausgangscommit")
        if before == "0" * 40:
            release = True
        else:
            subprocess.run(["git", "cat-file", "-e", before + "^{commit}"], check=True, cwd=ROOT)
            old = subprocess.run(["git", "show", before + ":plugin/plugin.yml"], cwd=ROOT, capture_output=True, text=True)
            if old.returncode:
                release = True
            else:
                previous = field(old.stdout, "version")
                if tuple(map(int, version.split("."))) < tuple(map(int, previous.split("."))):
                    raise SystemExit("Versionsnummer kleiner als auf main")
                release = previous != version
    build = ROOT / "build"
    build.mkdir(exist_ok=True)
    (build / "release-notes.md").write_text("\n\n".join(notes) + "\n")
    if output := os.getenv("GITHUB_OUTPUT"):
        with open(output, "a") as stream:
            print("version=" + version, "publish=" + str(release).lower(), sep="\n", file=stream)
    print("Bedrock Voice Chat " + version)


if __name__ == "__main__":
    check()
