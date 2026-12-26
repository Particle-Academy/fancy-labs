// The git-gitlab family through @particle-academy/fancy-git-gitlab. Twin of drive.php and drive.py.
import driver from '../git-hosts/drive.mjs';

export default async function (load, job) {
  const { GitError } = await load('@particle-academy/fancy-git');
  const { GitLabProvider } = await load(job.package);
  return driver(job, {
    GitError,
    make: (token, baseUrl) => new GitLabProvider({ token, baseUrl }),
    ref: (baseUrl) => ({ provider: 'gitlab', owner: 'group/sub', name: 'app', baseUrl }),
  });
}
