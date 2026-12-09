# Release notes — 1.0.12

- Importing or sharing a large course no longer fails after 10 seconds. Backup downloads and uploads
  had the short time limit meant for quick requests to the Exchange, so a backup too big to transfer
  in that time always failed. A transfer may now take up to an hour, and is given up after two
  minutes with almost no data moving. Quick requests keep the 10-second limit.
  Thanks to Loïc Tréhin (@LoicTrehin) for the report and the suggested fix (#6).
- A failed download no longer leaves its partly downloaded file on the server.
- The error for a failed download no longer shows the signed download link. The reason for the
  failure is in the debugging information.

An import runs while the page loads, so your web server's own time limit can still stop a very slow one.

No database or capability changes.
