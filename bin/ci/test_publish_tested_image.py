"""Exercise promotion trust boundaries without Docker, registry access or credentials."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).with_name('publish-tested-image.sh').resolve()
SOURCE = 'a' * 40
IMAGE_ID = 'sha256:' + 'b' * 64
DIGEST = 'sha256:' + 'c' * 64
BASH = (os.environ.get('BASH_EXECUTABLE') or
        ('C:/Program Files/Git/bin/bash.exe' if os.name == 'nt' else shutil.which('bash')))

DOCKER_STUB = r'''#!/usr/bin/env bash
set -eu
printf '%s\n' "$*" >> "$DOCKER_CALLS"
case "$1 $2" in
  'image load'|'image tag'|'image pull') ;;
  'image inspect')
    if [[ "${@: -1}" == cultivatrace:ci ]]; then
      printf '%s\n' "$STUB_LOADED_ID"
    else
      printf '%s\n' "$STUB_PULLED_ID"
    fi ;;
  'image push') printf 'sha: digest: %s size: 1234\n' "$STUB_DIGEST" ;;
  'login ghcr.io') cat >/dev/null ;;
  'logout ghcr.io') ;;
  *) echo "Unexpected Docker command: $*" >&2; exit 97 ;;
esac
'''


class PublishTestedImageTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='ct-promotion-test-')
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.stub_bin = self.root / 'bin'
        self.stub_bin.mkdir()
        stub = self.stub_bin / 'docker'
        stub.write_text(DOCKER_STUB, encoding='utf-8', newline='\n')
        stub.chmod(0o755)
        self.log = self.root / 'docker-calls.txt'
        archive = self.root / 'production-image.tar.gz'
        archive.write_bytes(b'opaque test archive: Docker load is stubbed\n')
        self.archive_sha = hashlib.sha256(archive.read_bytes()).hexdigest()
        (self.root / 'production-image.tar.gz.sha256').write_text(
            self.archive_sha + '  production-image.tar.gz\n', encoding='ascii', newline='\n')
        (self.root / 'source-sha.txt').write_text(SOURCE + '\n', encoding='ascii', newline='\n')
        (self.root / 'image-id.txt').write_text(IMAGE_ID + '\n', encoding='ascii', newline='\n')
        self.env = dict(os.environ, GITHUB_EVENT_NAME='push',
                        GITHUB_REF='refs/heads/main', GITHUB_REPOSITORY='rauzadaj/cultivaTrace',
                        GITHUB_SHA=SOURCE, GITHUB_ACTOR='test-actor', GHCR_TOKEN='test-only-placeholder',
                        TESTED_ARTIFACT_ID='123', GITHUB_RUN_ID='456',
                        GITHUB_SERVER_URL='https://github.com',
                        DOCKER_CALLS=self.log.as_posix(), STUB_LOADED_ID=IMAGE_ID,
                        STUB_PULLED_ID=IMAGE_ID, STUB_DIGEST=DIGEST,
                        STUB_BIN=self.stub_bin.as_posix())

    def run_script(self):
        # Set PATH inside Bash: Windows PATH separators differ from POSIX separators.
        return subprocess.run(
            [BASH, '-c', 'if command -v cygpath >/dev/null; then STUB_BIN="$(cygpath -u "$STUB_BIN")"; fi; '
             'export PATH="$STUB_BIN:$PATH"; '
             '[[ "$(command -v docker)" == "$STUB_BIN/docker" ]] || exit 98; '
             'exec bash "$1" "$2"',
             'promotion-test', SCRIPT.as_posix(), self.root.as_posix()],
            env=self.env, capture_output=True, text=True, timeout=30)

    def calls(self):
        return self.log.read_text().splitlines() if self.log.exists() else []

    def assert_rejected(self, result):
        self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertFalse((self.root / 'release.json').exists())

    def test_pull_request_rejected_before_docker(self):
        self.env['GITHUB_EVENT_NAME'] = 'pull_request'
        self.assert_rejected(self.run_script())
        self.assertEqual(self.calls(), [])

    def test_checksum_mismatch_rejected_before_docker(self):
        (self.root / 'production-image.tar.gz').write_bytes(b'tampered')
        self.assert_rejected(self.run_script())
        self.assertEqual(self.calls(), [])

    def test_source_mismatch_rejected_before_docker(self):
        (self.root / 'source-sha.txt').write_text('d' * 40, encoding='ascii', newline='\n')
        self.assert_rejected(self.run_script())
        self.assertEqual(self.calls(), [])

    def test_loaded_image_mismatch_rejected_before_login_or_push(self):
        self.env['STUB_LOADED_ID'] = 'sha256:' + 'e' * 64
        self.assert_rejected(self.run_script())
        self.assertTrue(any(c.startswith('image load ') for c in self.calls()))
        self.assertFalse(any(c.startswith(('login ', 'image push ')) for c in self.calls()))

    def test_pulled_digest_config_mismatch_rejected(self):
        self.env['STUB_PULLED_ID'] = 'sha256:' + 'f' * 64
        self.assert_rejected(self.run_script())
        self.assertIn('image pull ghcr.io/rauzadaj/cultivatrace@' + DIGEST, self.calls())
        self.assertIn('logout ghcr.io', self.calls())

    def test_valid_release_records_exact_tested_artifact(self):
        result = self.run_script()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        release = json.loads((self.root / 'release.json').read_text())
        self.assertEqual(release, {
            'sourceSha': SOURCE, 'imageId': IMAGE_ID,
            'image': 'ghcr.io/rauzadaj/cultivatrace@' + DIGEST,
            'tag': 'ghcr.io/rauzadaj/cultivatrace:sha-' + SOURCE,
            'manifestDigest': DIGEST, 'archiveSha256': self.archive_sha,
            'testedArtifactId': '123',
            'workflowRun': 'https://github.com/rauzadaj/cultivaTrace/actions/runs/456',
        })
        self.assertIn('logout ghcr.io', self.calls())
        self.assertFalse(any('build' in c for c in self.calls()))


if __name__ == '__main__':
    unittest.main(verbosity=2)
