# AbuseDetective

Sudden spikes in incoming spam/abuse. Detection only — Ravnsight never blocks,
filters or deletes anything; it tells you something abnormal is happening.

- `abuse.comment_spike` (warning): pending (unapproved) comments in the last
  hour over 50. Context: `count`.
- `abuse.registration_spike` (warning): new user accounts in the last hour over
  30 (bot signups). Context: `count`.

Cost: two cheap COUNT queries — throttled hourly (`ravndet_abuse_checked`
transient), never during a cron run.
