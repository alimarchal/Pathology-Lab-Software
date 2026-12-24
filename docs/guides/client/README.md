# Help inside the app and the printed manual

`user-guide-en.md` and `user-guide-ur.md` are the only source of the Help dialog (the `?` in the top bar) and of the two PDF manuals in this folder.

| Change | Then run |
|---|---|
| Words | `node scripts/guide/build.mjs` (dialog and PDFs), or with `--no-pdf` (dialog only) |
| Screens look different (do this before every release) | `LAB_PASSWORD=<demo password, see README> node scripts/guide/shoot.mjs`, then `node scripts/guide/build.mjs` |
| Some pictures only | the same with `ONLY=dues,sheet` |
| A new screen or topic | add it to `resources/help/map.json` (address, permission, search words, screen), then `build.mjs` |

- Needs Node, the project's `npm install` and Google Chrome; the pictures need a running lab with the demo data (`BASE_URL`, default `https://pathology.test`). `shoot.mjs` saves nothing in that lab.
- `{{key}}` in the text is a label from `resources/js/lib/i18n`: a renamed button is renamed here too after a build. The build stops when a label is gone or when the two languages differ.
- Pictures and their numbered places: `scripts/guide/shots.mjs`. The AI analysis is mentioned only in its own topic, because others do not see it.
- `php artisan test tests/Feature/Help` checks who sees which topic and that every screen has one.
