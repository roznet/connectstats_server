#!/usr/bin/env python3
"""Unit tests of the ops scripts' pure parts: python3 scripts/ops/test_ops.py (no Docker, no ssh)."""
import sys
import unittest
from datetime import datetime, timezone
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import deploy  # noqa: E402
import stack  # noqa: E402

BIG = ("bigint unsigned", "")


class Deploy(unittest.TestCase):
    def test_config_keys(self):
        php = """$this->api_config['a'] ?? 1; $api_config[ "b" ]; $this->config_int('c', 90);
                 new sql_helper( $api_config, 'db_queue' ); $other['d'];"""
        self.assertEqual(deploy.config_keys(php), {"a", "b", "c", "db_queue"})
        self.assertEqual(deploy.config_keys("$this->process->is_user_in_setting('e', $id); users_in_setting(self::SETTING)"), {"e"})

    def test_sample_keys(self):
        sample = """    'database' => '',
    's3_secret_key'=> '',
    // Who may ask, a list or 'all'. Default: nobody
    //'efforts_history_allowed_users' => array( ),
    // 'spaced' => 1,"""
        self.assertEqual(deploy.sample_keys(sample), {"database", "s3_secret_key", "efforts_history_allowed_users", "spaced"})

    def test_schema_check(self):
        self.assertEqual(deploy.schema_check(22, 21, 22)[0], deploy.OK)
        self.assertEqual(deploy.schema_check(21, 21, 22)[0], deploy.UNKNOWN)  # not applied yet: mark-prod must wait
        self.assertEqual(deploy.schema_check(20, 21, 22)[0], deploy.PROBLEM)
        self.assertEqual(deploy.schema_check(22, 22, 21)[0], deploy.PROBLEM)  # rolled back
        self.assertEqual(deploy.schema_check(None, 21, 22)[0], deploy.PROBLEM)

    def test_long_running(self):
        ps = """  PID  PPID ELAPSED COMMAND
                  1     0   90000 /usr/bin/tini -- connectstats-worker
                 10     1   90000 php runqueue.php 0
                 11    10      20 sh -c php runfitfiles.php 12
                 12    11      20 php runfitfiles.php 12
                 13    10     900 php runfitfiles.php 13
                 20     1     500 php cleanup.php --execute"""
        others, workers = deploy.long_running(ps, "worker")
        self.assertEqual(workers, 1)
        self.assertEqual(others, ["worker: php runfitfiles.php 13 (900s)",
                                  "worker: php cleanup.php --execute (500s)"])

    def test_cron_near(self):
        def at(*t):
            return deploy.cron_near(datetime(2026, *t, tzinfo=timezone.utc))
        self.assertEqual(at(12, 19, 7, 25), ["check-status at 07:35Z"])
        self.assertEqual(at(12, 19, 12, 0), [])
        self.assertEqual(at(12, 18, 4, 44), [])  # a Friday
        self.assertEqual(at(12, 19, 4, 44), ["maintenance at 04:44Z"])

    def test_areas(self):
        self.assertEqual(deploy.areas(["designs/x.md", "README.md"]), {"docs"})
        self.assertEqual(deploy.areas(["docker/README.md"]), {"docs"})
        self.assertEqual(deploy.areas(["docker/mysql/Dockerfile", ".htaccess"]), {"mysql", "php"})

    def test_mcp(self):
        code, docs = ["mcp_server/connectstats_mcp/server.py"], ["mcp_server/README.md", "mcp_server/tests/test_oauth.py"]
        self.assertEqual(deploy.areas(["mcp_server/create_db_user.sh"]), {"mcp"})
        self.assertTrue(deploy.mcp_image_changed(code))
        self.assertFalse(deploy.mcp_image_changed(docs))
        self.assertEqual(deploy.mcp_plan("", code)[0], "skip")
        self.assertEqual(deploy.fit_reader_settings("CS_FIT_READER_SECRET\nCS_FIT_READER_DB_PASSWORD")[0], "ok")
        self.assertEqual(deploy.fit_reader_settings("CS_FIT_READER_SECRET")[:2], ("warn", "CS_FIT_READER_DB_PASSWORD not set"))
        self.assertEqual(deploy.mcp_plan("exited", code)[0], "warn")
        self.assertEqual(deploy.mcp_plan("running", docs), ("ok", "running", "build and switch it too, nothing changes in it"))

    def compare(self, before, after, fresh, after_idx=None, fresh_idx=None, rows=None):
        return deploy.compare_schema(before, after, fresh, after_idx or {}, fresh_idx or {}, rows or {})

    def test_schema_old_format_table(self):
        """PR 29: the table existed in an old format, so the new one was never created."""
        old = {("backfills", "token_id"): BIG}
        new = {("backfills", "kind"): ("varchar(16)", "")}
        found = self.compare(old, old, new, {}, {"backfills": {(True, ("kind",))}})
        self.assertEqual([s for s, _ in found], ["problem", "problem"])

    def test_schema_changes(self):
        before = {("activities", "a"): ("text", ""), ("activities", "gone"): BIG}
        after = {("activities", "a"): ("mediumtext", ""), ("activities", "new"): BIG}
        found = self.compare(before, after, after, rows={"activities": 3_000_000})
        self.assertTrue(all(s == "warn" for s, _ in found))
        text = "\n".join(m for _, m in found)
        for part in ("removes activities.gone", "rewrites the table", "adds activities.new"):
            self.assertIn(part, text)

    def test_schema_clean(self):
        same = {("t", "id"): ("bigint unsigned", "auto_increment")}
        self.assertEqual(self.compare(same, same, same), [])
        lost = {("t", "id"): ("bigint unsigned", "")}
        self.assertIn("problem", [s for s, _ in self.compare(same, lost, same)])

    def test_parse_ts(self):
        self.assertEqual(deploy.parse_ts("2026-12-19T10:00:00.123456789Z"),
                         datetime(2026, 12, 19, 10, 0, 0, 123456, timezone.utc))
        self.assertIsNone(deploy.parse_ts("yesterday"))

    def test_exit_code(self):
        rep = deploy.Report("x")
        rep.add("a", deploy.WARN)
        self.assertEqual(rep.exit_code, 0)
        rep.add("b", deploy.UNKNOWN)
        self.assertEqual(rep.exit_code, 2)
        rep.add("c", deploy.PROBLEM)
        self.assertEqual(rep.exit_code, 1)


class Stack(unittest.TestCase):
    def test_worktree_env(self):
        sample = (stack.REPO / ".env.sample").read_text()
        env = stack.read_env(stack.worktree_env(sample, stack.slug("Issue_32+fix"), 8091, 3311, 8491))
        self.assertEqual((env["COMPOSE_PROJECT_NAME"], env["IMAGE_TAG"], env["APP_PORT"], env["DB_PORT"], env["MCP_PORT"]),
                         ("cs-issue-32-fix", "issue-32-fix", "8091", "3311", "8491"))

    def test_secret_in_log(self):
        for line in ("Bearer csmcp_abcdefgh123", 'GET /authorize?client_id=x&state=abc', "/callback?code=x", "code_challenge=abc"):
            self.assertTrue(stack.SECRET_IN_LOG.search(line), line)
        for line in ("sign-in 4: code of pairing 7 typed", "connection 3: refresh_token invalid_grant", "cookie csmcp_login_dev"):
            self.assertFalse(stack.SECRET_IN_LOG.search(line), line)


if __name__ == "__main__":
    unittest.main()
