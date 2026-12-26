// The git-github family through @particle-academy/fancy-git-github. Twin of drive.php and drive.py.
import driver from '../git-hosts/drive.mjs';

export default async function (load, job) {
  const { GitError } = await load('@particle-academy/fancy-git');
  const { GitHubProvider } = await load(job.package);
  return driver(job, {
    GitError,
    make: (token, baseUrl) => new GitHubProvider({ token, baseUrl }),
    ref: (baseUrl) => ({ provider: 'github', owner: 'octo', name: 'app', baseUrl }),
  });
}
