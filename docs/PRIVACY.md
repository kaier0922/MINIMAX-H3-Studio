# Privacy and secret handling

This source snapshot includes the live database schema only. Production rows and user-generated content are excluded, including admin accounts, password hashes, workflow/task prompts, task events, access records, media metadata, local file paths, voice profiles, and post-processing history.

The repository contains no third-party API key values, access tokens, SSH keys, certificates, `.env` files, database dumps, uploaded media, generated outputs, session files, or backups. Keep private credentials in a deployment-only environment file and do not include that file in commits.
