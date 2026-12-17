"""Rebuild the approved public legal images from external PDF sources.

Requires Poppler pdftoppm 26.11.0 and pypdf==6.21.4. Source PDFs remain outside the repo.
Run: python tools/generate_legal_documents.py --sources DIRECTORY --pdftoppm EXE
Use --verify-only to check sources and committed assets without writing anything.
"""

import argparse
import hashlib
import json
from pathlib import Path
import re
import struct
import subprocess
import tempfile

from pypdf import PdfReader
from pypdf import __version__ as PYPDF_VERSION


ROOT = Path(__file__).resolve().parents[1]
RENDERER_VERSION = "26.11.0"
DPI = 180
BOOKING_IDS = ("integrazione", "era", "allegato-a")
SOURCES = [
    ("integrazione", "Condizioni delle prenotazioni online", "Integrazione_AMD_Rent_prenotazioni_online.pdf", "e76a60a749f5780e7fdb1848ff8a83e1a92959d40bde082e31deb23a01f95139", 1),
    ("amd-rent", "Condizioni generali AMD Rent", "AMD RENT Condiz. generali - 2026-12-17.pdf", "fc60e7d1b28ff429df185c3e86008fae921f483f3c99e297d91af1bcf9a4e1e1", 10),
    ("era", "Condizioni generali ERA", "ERA_Condizioni_Generali_13_articoli - 2026-12-16.pdf", "76e688efade530f20ff87c8510920687759f143bc3baae0eba381cc7dc37de8f", 3),
    ("allegato-a", "Allegato A — Tariffario", "AMD_RENT_Allegato_A_aggiornato.pdf", "27decfe6a140f9b4afd939675d57f1dd8c98e7902ca28b06bcbb447d82b559c0", 4),
]


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def write_immutable(path, data):
    # A versioned asset must never change silently, even after a renderer upgrade.
    if path.exists():
        if path.read_bytes() != data:
            raise RuntimeError(f"Existing immutable asset differs: {path.name}")
        return
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes(data)


def rental_clauses(source):
    text = "\n".join(page.extract_text() for page in PdfReader(source).pages)
    matches = list(re.finditer(r"^Articolo (\d+)\s+–\s+([^\n]+)", text, re.MULTILINE))
    if [int(m[1]) for m in matches] != list(range(1, 14)):
        raise RuntimeError("The ERA source must contain exactly articles 1 through 13")
    sections = []
    for index, match in enumerate(matches):
        body = text[match.end():matches[index + 1].start() if index + 1 < len(matches) else len(text)]
        if index == 12:
            body = body.split("Letto, approvato e sottoscritto.", 1)[0]
        sections.append({"n": int(match[1]), "title": " ".join(match[2].split()), "body": " ".join(body.split())})
    quote = lambda value: json.dumps(value, ensure_ascii=False)
    lines = ["<?php", "", "/** Exact approved ERA wording; generated from the verified external PDF. */", "return [", "    'title' => 'CONDIZIONI GENERALI DI NOLEGGIO',", "    'subtitle' => 'ERA – Divisione Rent AMD Mobility SRLS',", "    'sections' => ["]
    for section in sections:
        lines += ["        [", f"            'n' => {section['n']},", f"            'title' => {quote(section['title'])},", f"            'body' => {quote(section['body'])},", "        ],"]
    lines += ["    ],", "];", ""]
    return "\n".join(lines).encode("utf-8")


def main():
    if PYPDF_VERSION != "6.21.4":
        raise RuntimeError("Reproduction requires pypdf==6.21.4")
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--sources", required=True, type=Path)
    parser.add_argument("--integration", type=Path, help="External PDF of the online booking supplement")
    parser.add_argument("--pdftoppm", default="pdftoppm")
    parser.add_argument("--verify-only", action="store_true")
    args = parser.parse_args()
    source_dir = args.sources.resolve(strict=True)
    if source_dir == ROOT or ROOT in source_dir.parents:
        raise RuntimeError("PDF sources must remain outside the project")
    manifest_path = ROOT / "config/legal_documents_manifest.json"
    manifest = json.loads(manifest_path.read_text(encoding="utf-8")) if manifest_path.exists() else {"schema": 1, "documents": {}}
    if not args.verify_only:
        version = subprocess.run([args.pdftoppm, "-v"], capture_output=True, check=True, text=True)
        if f"pdftoppm version {RENDERER_VERSION}" not in version.stdout + version.stderr:
            raise RuntimeError(f"Reproduction requires pdftoppm {RENDERER_VERSION}")
    for identifier, title, filename, digest, count in SOURCES:
        source = args.integration.resolve(strict=True) if identifier == "integrazione" and args.integration else source_dir / filename
        if ROOT in source.resolve().parents:
            raise RuntimeError("The PDF source must remain outside the project")
        if sha256(source.read_bytes()) != digest:
            raise RuntimeError(f"Unapproved PDF checksum: {filename}")
        if len(PdfReader(source).pages) != count:
            raise RuntimeError(f"Unexpected number of pages: {filename}")
        versions = manifest["documents"].setdefault(identifier, {})
        if args.verify_only:
            document = versions[digest]
            if len(document["pages"]) != count:
                raise RuntimeError(f"Unexpected asset count: {identifier}")
            for page in document["pages"]:
                target = (ROOT / "public" / page["path"]).resolve(strict=True)
                if ROOT / "public/legal-documents" not in target.parents or sha256(target.read_bytes()) != page["sha256"]:
                    raise RuntimeError(f"Legal asset integrity failure: {identifier}")
        else:
            with tempfile.TemporaryDirectory(prefix="amd-legal-render-") as temporary:
                prefix = Path(temporary) / "page"
                subprocess.run([args.pdftoppm, "-png", "-r", str(DPI), "-aa", "yes", "-aaVector", "yes", str(source), str(prefix)], check=True, capture_output=True)
                images = sorted(Path(temporary).glob("page-*.png"), key=lambda path: int(path.stem.split("-")[-1]))
                if len(images) != count:
                    raise RuntimeError(f"Incomplete PDF rasterization: {identifier}")
                pages = []
                for number, image in enumerate(images, 1):
                    data = image.read_bytes()
                    width, height = struct.unpack(">II", data[16:24])
                    relative = f"legal-documents/{identifier}/{digest}/page-{number:02d}.png"
                    write_immutable(ROOT / "public" / relative, data)
                    pages.append({"number": number, "path": relative, "sha256": sha256(data), "width": width, "height": height})
                document = {"id": identifier, "title": title, "sha256": digest, "renderer": f"pdftoppm {RENDERER_VERSION}", "dpi": DPI, "pages": pages}
                if digest in versions and versions[digest] != document:
                    raise RuntimeError(f"Existing immutable manifest differs: {identifier}")
                versions[digest] = document
        if identifier == "era":
            clauses = rental_clauses(source)
            clauses_path = ROOT / "config/rental_clauses.php"
            if args.verify_only:
                if clauses_path.read_bytes() != clauses:
                    raise RuntimeError("ERA wording differs from the approved source")
            else:
                clauses_path.write_bytes(clauses)
    source_hashes = {identifier: digest for identifier, _, _, digest, _ in SOURCES}
    references = [{"id": identifier, "sha256": source_hashes[identifier]} for identifier in BOOKING_IDS]
    version_id = sha256(json.dumps(references, separators=(",", ":")).encode("utf-8"))
    if args.verify_only:
        if manifest.get("booking_versions", {}).get(version_id) != references:
            raise RuntimeError("The approved booking collection is missing")
    else:
        manifest.setdefault("booking_versions", {})[version_id] = references
        manifest_path.write_text(json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8", newline="\n")
    page_count = sum(count for _, _, _, _, count in SOURCES)
    print(f"Verified {len(SOURCES)} source PDFs and {page_count} immutable legal page images.")


if __name__ == "__main__":
    main()
