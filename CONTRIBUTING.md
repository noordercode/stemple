# Contributing to Stemple

Thanks for your interest in Stemple.

## Bug reports & feature requests

Open an issue. For bugs, please include:

- WordPress + PHP version, and browser/OS
- Steps to reproduce
- Any console errors or relevant log output

## Pull requests

PRs are welcome under the project's GPLv2-or-later license — by submitting one, you agree your contribution is licensed under the same terms. Please:

- Keep changes focused; one concern per PR
- Match the existing code style
- If you touch the player runtime, edit the modules in `stemple/assets/src/` and run `npm run build` so `assets/dist/stemple.js` is regenerated (the build is a zero-dependency Node script)

## A note on sync

The playback sync engine — the prebuffer gate, the per-stem PI controller, and the "pause everything rather than drift" contract — is deliberately tuned and field-tested. Changes there are held to a high bar; please open an issue to discuss before sending a PR that alters sync timing or thresholds.

## Security

Please report security issues privately to security@noordersound.com rather than in a public issue.
