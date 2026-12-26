"""The git-github family through the fancy-git-github Python package. Twin of drive.php and drive.mjs."""

import importlib.util
import os

from fancy_git_github import GitHubProvider

SHARED = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "git-hosts", "drive.py")


def driver(job):
    spec = importlib.util.spec_from_file_location("flabs_git_hosts", SHARED)
    shared = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(shared)
    return shared.driver(job, GitHubProvider.with_token, lambda base: {"provider": "github", "owner": "octo", "name": "app", "baseUrl": base})
