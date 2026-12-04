#!/usr/bin/env python3
"""Reject floating Docker references and divergent PostgreSQL integration images."""
import re
from pathlib import Path

root = Path(__file__).resolve().parents[2]
digest = re.compile(r"^[\w./:-]+@sha256:[0-9a-f]{64}$")
references = []
stages = set()
for line in (root / "Dockerfile").read_text().splitlines():
    match = re.match(r"FROM\s+(\S+)(?:\s+AS\s+(\S+))?", line, re.I)
    if match:
        reference, alias = match.groups()
        if reference not in stages:
            references.append(("Dockerfile", reference))
        if alias:
            stages.add(alias)
    match = re.search(r"^COPY\s+--from=(\S+)", line)
    if match and match[1] not in stages:
        references.append(("Dockerfile", match[1]))

for relative in ["docker-compose.yml", ".github/workflows/symfony.yml"]:
    for line in (root / relative).read_text().splitlines():
        match = re.match(r"\s*image:\s*['\"]?([^'\"\s]+)", line)
        if match:
            references.append((relative, match[1]))

smoke = (root / "bin/ci/smoke-production-image.sh").read_text()
smoke_postgres = re.findall(r"postgres:16(?:@sha256:[0-9a-f]{64})?", smoke)
if len(smoke_postgres) != 1:
    raise SystemExit("Expected one explicit PostgreSQL 16 smoke image")
references.append(("smoke", smoke_postgres[0]))
invalid = [(path, ref) for path, ref in references if not digest.fullmatch(ref)]
if invalid:
    raise SystemExit(f"Unpinned Docker references: {invalid}")
ci_postgres = [ref for path, ref in references if path == ".github/workflows/symfony.yml" and ref.startswith("postgres:")]
if ci_postgres != smoke_postgres:
    raise SystemExit("PostgreSQL CI and smoke digests differ; update both in the same PR")
print(f"Validated {len(references)} pinned Docker references.")
