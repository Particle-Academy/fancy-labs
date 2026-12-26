"""Runs one family's job through its Python package, as a consumer would.

    python -I -B harness.py <job.json>

The family's drive.py has `driver(job) -> (ops, error)`, the same contract as
harness.php. Each case runs inside a measured step, so only the package code a
case executed is credited (lanes/python/behaviour_coverage.py).
"""

import importlib.util
import json
import sys


def module(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    loaded = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(loaded)
    return loaded


def main():
    with open(sys.argv[1], encoding="utf-8") as file:
        job = json.load(file)
    with open(job["input"], encoding="utf-8") as file:
        cases = json.load(file)["cases"]
    coverage = module("flabs_measure", job["measure"]).BehaviourCoverage(kind="judged-steps")
    ops, error = module("flabs_driver", job["driver"]).driver(job)

    answers = []
    coverage.start()
    try:
        for case in cases:
            answer = {"id": case["id"]}
            try:
                with coverage.request():
                    answer["ok"] = ops[case["op"]](case["args"])
                json.dumps(answer, allow_nan=False)
            except Exception as problem:  # every refusal is an answer
                answer = {"id": case["id"], "error": error(problem) or f"unexpected: {type(problem).__name__}: {problem}"}
            answers.append(answer)
    finally:
        coverage.stop()

    with open(job["out"], "w", encoding="utf-8") as file:
        json.dump({"runtime": f"python {sys.version.split()[0]}", "answers": answers}, file, ensure_ascii=False, indent=1)
    with open(job["loaded"], "w", encoding="utf-8") as file:
        json.dump(coverage.report(), file, indent=1)


main()
