"""Exercise the real local installer in a temporary checkout with a Docker stub."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


@unittest.skipIf(os.getuid() == 0, "The local installer requires an unprivileged user")
class PrivateDirectoryTest(unittest.TestCase):
    def setUp(self):
        fixture = tempfile.TemporaryDirectory()
        self.addCleanup(fixture.cleanup)
        self.base = Path(fixture.name).resolve()
        self.root = self.base / "checkout"
        self.root.mkdir()
        self.start = self.root / "start.sh"
        shutil.copy(Path(__file__).resolve().parents[1] / "start.sh", self.start)
        self.log = self.base / "calls"
        docker = self.base / "docker"
        docker.write_text("""#!/bin/sh
set -eu
echo "$1 $CHRONO_LARAVEL_PRIVATE_PARENT" >> "$TEST_LOG"
if [ "$1" = build ] && [ -n "${TEST_REDIRECT:-}" ]; then
    rmdir "$CHRONO_LARAVEL_PRIVATE_PARENT"
    ln -s "$TEST_REDIRECT" "$CHRONO_LARAVEL_PRIVATE_PARENT"
fi
case "$*" in
    *chrono:prepare-fresh*) echo '{"directory": "/var/lib/chrono-laravel/chrono-fresh-0123456789abcdef01234567"}';;
esac
""")
        docker.chmod(0o700)

    def start_with(self, path, **extra):
        env = {
            "PATH": f"{self.base}:/usr/bin:/bin",
            "CHRONO_DATA_DIR": str(path),
            "CHRONO_HOST": "localhost",
            "TEST_LOG": str(self.log),
            **extra,
        }
        return subprocess.run(["bash", self.start], env=env, capture_output=True, text=True, timeout=10)

    def test_checkout_aliases_refused_before_creation(self):
        alias = self.base / "alias"
        alias.symlink_to(self.root)
        for path in [alias / "private", self.base / "missing/../checkout/private", self.root]:
            with self.subTest(path=path):
                result = self.start_with(path)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("outside the checkout", result.stderr)
                self.assertFalse((self.root / "private").exists())
                self.assertFalse(self.log.exists())

    def test_unprotected_directory_is_not_adopted(self):
        public = self.base / "public"
        public.mkdir()
        public.chmod(0o755)
        result = self.start_with(public)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("mode 700", result.stderr)
        self.assertEqual(public.stat().st_mode & 0o777, 0o755)
        self.assertFalse(self.log.exists())

    def test_foreign_owner_is_not_adopted(self):
        private = self.base / "foreign"
        private.mkdir(mode=0o700)
        # Simulate another owner without requiring root or changing any real UID.
        stat = self.base / "stat"
        stat.write_text("#!/bin/sh\necho '0:700'\n")
        stat.chmod(0o700)
        result = self.start_with(private)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("current user", result.stderr)
        self.assertFalse(self.log.exists())

    def test_changed_directory_stops_before_compose(self):
        result = self.start_with(self.base / "private", TEST_REDIRECT=str(self.root))
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("changed during startup", result.stderr)
        self.assertNotIn("compose", self.log.read_text())
        self.assertFalse((self.root / "local.env").exists())

    def test_fresh_and_repeat_use_canonical_private_path(self):
        alias = self.base / "alias"
        alias.symlink_to(self.base)
        data = self.base / "private data"
        for selected in [alias / data.name, ""]:
            result = self.start_with(selected, CHRONO_LARAVEL_PRIVATE_PARENT=str(self.root))
            self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(data.stat().st_mode & 0o777, 0o700)
        self.assertEqual((self.root / ".chrono-data-dir").read_text(), str(data) + "\n")
        self.assertTrue(all(line.endswith(" " + str(data)) for line in self.log.read_text().splitlines()))


if __name__ == "__main__":
    unittest.main()
