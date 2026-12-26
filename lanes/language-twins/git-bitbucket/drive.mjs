// The git-bitbucket family through @particle-academy/fancy-git-bitbucket. Twin of drive.php and drive.py.
import driver from '../git-hosts/drive.mjs';

export default async function (load, job) {
  const { GitError } = await load('@particle-academy/fancy-git');
  const { BitbucketProvider } = await load(job.package);
  return driver(job, {
    GitError,
    make: (token, baseUrl) => new BitbucketProvider({ token, baseUrl }),
    ref: () => ({ provider: 'bitbucket', owner: 'team', name: 'app' }),
  });
}
