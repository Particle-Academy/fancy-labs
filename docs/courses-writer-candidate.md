# The courses host's selected writer

An installed `fine-print` host-path candidate is selected alongside
`laravel-courses` by the courses host lane. Both path repositories are resolved
in the isolated host, with the writer's recorded version as a Composer alias.
Neither the lab's vendor directory nor the candidate registry is changed by a run.
The existing candidate installer retains the previous entry and artifact for
exact restoration.

The cache includes the selected writer's full commit and verified file digest.
An invalid or changed retained artifact refuses preparation; it never silently
falls back to a release. Other installed candidates do not affect this host.
Without a selected writer, the courses package's existing dependency range is
unchanged.

The run checks the loaded package's measured `used` reference and compares all
installed writer files with the retained candidate. A missing load, another
commit, changed bytes, or a selection changed during capture makes the run red
and removes that writer's candidate credit. These checks supplement the existing
lock and installed-package checks. They do not replace the course behaviour
checks or award credit from a dependency list.

The worker repeats the selected-byte check before persisting package usage, so a changed host or selection cannot recover credit from the lockfile.
