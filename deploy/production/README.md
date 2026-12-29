# Production runtime

`compose.yaml` is what runs on the production host. It is the staging
container set (`deploy/staging/compose.yaml`, read that README first) with the
production differences listed at the top of the file. The production go-live
checklist is `docs/engineering/PRODUCTION-GO-LIVE.md`; the design is in
`docs/security/THREAT-MODEL-DEPLOY-PIPELINE.md` §10.

- **Same images, same agent.** The php image carries both container sets. The
  deploy agent (`deploy/staging/host/paxoficloud-deploy`) reads
  `/etc/paxoficloud-deploy/environment` and, on a production host, takes
  `/app/deploy/production/compose.yaml` out of each release.
- **Tested on every pull request.** CI runs
  `SMOKE_ENV=production deploy/staging/smoke-test.sh` against the release
  images, and `deploy/staging/host/test-deploy-agent.sh` releases them on a
  simulated production host and flips the registrar write switch.
- **Write switches.** `switch registrar-writes on|off`,
  `switch dns-writes on|off`, `switch hosting-writes on|off` and
  `switch hosting-deletions on|off` (production only) write or remove the one-line
  file that only the provider worker reads, then recreate that worker.
- **Backups.** `host/paxoficloud-backup` (installed by cloud-init, hourly
  timer) and `restore-test.sh` (used by the Restore Drill workflow and before every
  restore). `restore <sha>` and `restore-finish` load a backup into a new, empty
  server (pipeline threat model §13); `test-restore.sh` loses a server and brings
  it back with real images. See PRODUCTION-GO-LIVE §5.
