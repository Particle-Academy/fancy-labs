"""Offline collector contract. Tiny distributions isolate ownership, not workbook correctness."""
import asyncio
import base64
import contextlib
import csv
import hashlib
import importlib
import importlib.util
from importlib.metadata import distributions as discover_distributions
import io
import json
from pathlib import Path
import sys
import tempfile
import threading
import unittest

HELPER = Path(__file__).resolve().parents[2] / "lanes/python/behaviour_coverage.py"


class BehaviourCoverageTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix="flabs-python-behaviour-")
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.names = []
        sys.path.insert(0, str(self.root))
        self.addCleanup(lambda: sys.path.remove(str(self.root)))
        self.addCleanup(self.unload)
        self.assertTrue(HELPER.is_file(), "Python import-only collector has no behavioral measurement")
        spec = importlib.util.spec_from_file_location("lab_behaviour", HELPER)
        self.helper = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.helper)
        # Enumerate real metadata only from this fixture. Ubuntu system Python
        # may expose apt-managed distributions with no wheel RECORD at all.
        # Production's missing-ownership refusal remains unchanged.
        self.helper.distributions = lambda: discover_distributions(path=[str(self.root)])

    def unload(self):
        for name in list(sys.modules):
            if any(name == n or name.startswith(n + ".") for n in self.names):
                del sys.modules[name]
        importlib.invalidate_caches()

    def package(self, name="fancy-holy-sheet", module="lab_workbook", source=None, commit="a" * 40):
        self.names.append(module.split(".")[0])
        path = self.root.joinpath(*module.split("."))
        path.parent.mkdir(parents=True, exist_ok=True)
        path = path.with_suffix(".py")
        path.write_text(source or "class ArchiveRefused(Exception): pass\ndef read_workbook(): return 42\n", encoding="utf8")
        meta = self.root / (name.replace("-", "_") + "-1.2.3.dist-info")
        meta.mkdir()
        (meta / "METADATA").write_text(f"Metadata-Version: 2.1\nName: {name}\nVersion: 1.2.3\n", encoding="utf8")
        (meta / "direct_url.json").write_text(json.dumps({"url": "https://github.com/Particle-Academy/" + name,
            "vcs_info": {"vcs": "git", "commit_id": commit}}), encoding="utf8")
        record = io.StringIO()
        writer = csv.writer(record)
        for file in [path, meta / "METADATA", meta / "direct_url.json"]:
            digest = base64.urlsafe_b64encode(hashlib.sha256(file.read_bytes()).digest()).decode().rstrip("=")
            writer.writerow([file.relative_to(self.root).as_posix(), "sha256=" + digest, file.stat().st_size])
        (meta / "RECORD").write_text(record.getvalue(), encoding="utf8", newline="")
        importlib.invalidate_caches()
        return path, meta

    def measure(self, body):
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()
        try:
            with collector.request():
                body()
        finally:
            collector.stop()
        return collector.report()

    def used(self, report):
        return report["behaviour"]["distributions"]

    def test_system_distribution_without_record_does_not_affect_private_fixture(self):
        self.package()
        with tempfile.TemporaryDirectory(prefix="flabs-system-python-") as system:
            meta = Path(system) / "system_tool-1.0.dist-info"
            meta.mkdir()
            (meta / "METADATA").write_text("Metadata-Version: 2.1\nName: system-tool\nVersion: 1.0\n", encoding="utf8")
            sys.path.insert(0, system)
            try:
                report = self.measure(lambda: None)
            finally:
                sys.path.remove(system)
        self.assertEqual(["fancy-holy-sheet"], [row["name"] for row in report["installed"]])
        self.assertEqual([], self.used(report))

    def test_installed_unimported_and_exception_type_setup_are_not_behavior(self):
        self.package()
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        module = importlib.import_module("lab_workbook")
        handlers = {module.ArchiveRefused: object()}
        self.assertEqual(1, len(handlers))
        collector.start()
        with collector.request():
            pass
        collector.stop()
        report = collector.report()
        self.assertIn("fancy-holy-sheet", [d["name"] for d in report["installed"]])
        self.assertIn("fancy-holy-sheet", [d["name"] for d in report["distributions"]])
        self.assertEqual([], self.used(report))

    def test_installed_without_import_is_distinct(self):
        self.package()
        report = self.measure(lambda: None)
        self.assertEqual([], report["distributions"])
        self.assertEqual([], self.used(report))
        self.assertIn("fancy-holy-sheet", [d["name"] for d in report["installed"]])

    def test_lazy_import_does_not_credit_module_initialization_or_its_helper_calls(self):
        self.package(source="def initialize(): return 1\ninitialized = initialize()\nclass ArchiveRefused(Exception): pass\n")
        report = self.measure(lambda: importlib.import_module("lab_workbook"))
        self.assertEqual([], self.used(report))
        self.assertEqual(1, len(report["distributions"]))

    def test_real_function_call_records_exact_commit_and_file_hash(self):
        path, _ = self.package()
        module = importlib.import_module("lab_workbook")
        report = self.measure(lambda: self.assertEqual(42, module.read_workbook()))
        row = self.used(report)[0]
        self.assertEqual("a" * 40, row["commit"])
        self.assertEqual([str(path.resolve())], row["files"])
        self.assertEqual(hashlib.sha256(path.read_bytes()).hexdigest(), row["source_hashes"][str(path.resolve())])
        self.assertGreaterEqual(row["calls"], 1)

    def test_async_and_threaded_request_calls_are_measured(self):
        self.package(source="async def async_call(): return 1\ndef threaded_call(): return 2\n")
        module = importlib.import_module("lab_workbook")

        async def request():
            self.assertEqual(1, await module.async_call())
            self.assertEqual(2, await asyncio.to_thread(module.threaded_call))
            worker = threading.Thread(target=collector.bind(module.threaded_call))
            worker.start()
            worker.join()

        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()
        with collector.request():
            asyncio.run(request())
        collector.stop()
        row = self.used(collector.report())[0]
        self.assertGreaterEqual(row["calls"], 3)

    def test_namespace_ownership_uses_record_files_not_top_level_guessing(self):
        self.package(name="fancy-one", module="lab_namespace.one", source="def call(): return 1\n")
        self.package(name="fancy-two", module="lab_namespace.two", source="def call(): return 2\n")
        one, two = importlib.import_module("lab_namespace.one"), importlib.import_module("lab_namespace.two")
        report = self.measure(one.call)
        self.assertEqual(["fancy-one"], [d["name"] for d in self.used(report)])
        self.assertEqual(["fancy-one", "fancy-two"], [d["name"] for d in report["distributions"]])

    def test_calls_outside_judged_requests_do_not_count(self):
        self.package()
        module = importlib.import_module("lab_workbook")
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()
        module.read_workbook()
        with collector.request():
            pass
        collector.stop()
        self.assertEqual([], self.used(collector.report()))

    def test_unrelated_background_thread_does_not_gain_credit_from_overlapping_request(self):
        self.package()
        module = importlib.import_module("lab_workbook")
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()
        ready = threading.Event()
        go = threading.Event()

        def background():
            ready.set()
            go.wait()
            module.read_workbook()

        worker = threading.Thread(target=background)
        worker.start()
        ready.wait()
        with collector.request():
            go.set()
            worker.join()
        collector.stop()
        self.assertEqual([], self.used(collector.report()))

    def test_unrelated_async_task_does_not_gain_credit_from_overlapping_request(self):
        self.package()
        module = importlib.import_module("lab_workbook")
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()

        async def scenario():
            go = asyncio.Event()

            async def background():
                await go.wait()
                module.read_workbook()

            task = asyncio.create_task(background())
            with collector.request():
                go.set()
                await task

        asyncio.run(scenario())
        collector.stop()
        self.assertEqual([], self.used(collector.report()))

    def test_a_closed_async_window_does_not_gain_credit_during_a_later_request(self):
        self.package()
        module = importlib.import_module("lab_workbook")
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()

        async def scenario():
            go = asyncio.Event()

            async def late():
                await go.wait()
                module.read_workbook()

            with collector.request():
                task = asyncio.create_task(late())
            with collector.request():
                go.set()
                await task

        asyncio.run(scenario())
        collector.stop()
        self.assertEqual([], self.used(collector.report()))

    def test_a_bound_thread_from_a_closed_window_does_not_gain_later_credit(self):
        self.package()
        module = importlib.import_module("lab_workbook")
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()
        with collector.request():
            callback = collector.bind(module.read_workbook)
        with collector.request():
            thread = threading.Thread(target=callback)
            thread.start()
            thread.join()
        collector.stop()
        self.assertEqual([], self.used(collector.report()))

    def test_source_mutation_and_missing_source_fail_closed(self):
        for mode in ["change", "delete"]:
            with self.subTest(mode=mode):
                path, _ = self.package(name="fancy-" + mode, module="lab_" + mode)
                module = importlib.import_module("lab_" + mode)
                collector = self.helper.BehaviourCoverage(environment=str(self.root))
                collector.start()
                with collector.request():
                    module.read_workbook()
                collector.stop()
                if mode == "change":
                    path.write_text("tampered", encoding="utf8")
                else:
                    path.unlink()
                with self.assertRaisesRegex(RuntimeError, "Python"):
                    collector.report()

    def test_commit_mutation_and_missing_record_fail_closed(self):
        path, meta = self.package()
        module = importlib.import_module("lab_workbook")
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()
        with collector.request():
            module.read_workbook()
        collector.stop()
        (meta / "direct_url.json").write_text("{}", encoding="utf8")
        with self.assertRaisesRegex(RuntimeError, "Python"):
            collector.report()
        (meta / "RECORD").unlink()
        with self.assertRaisesRegex(RuntimeError, "Python"):
            self.measure(module.read_workbook)

    def test_removing_profile_hook_is_incomplete_not_import_fallback(self):
        self.package()
        collector = self.helper.BehaviourCoverage(environment=str(self.root))
        collector.start()
        with collector.request():
            sys.setprofile(None)
        with self.assertRaisesRegex(RuntimeError, "Python"):
            collector.stop()


if __name__ == "__main__":
    unittest.main(verbosity=2)
