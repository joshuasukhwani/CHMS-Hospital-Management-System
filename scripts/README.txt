CHMS operations moved to the release tool (Milestone 2). From the release folder:
  setup\setup.bat backup-full | backup-incremental | backup-verify | restore | monitor | schedule
The Milestone 1 scripts that lived here were removed: verify.bat could report success after a mismatch,
restore.bat replaced the live database, and they used fixed names and paths. See INSTALL.md.
