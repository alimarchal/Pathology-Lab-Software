---
name: react-ui
description: Inertia + React + TypeScript + Tailwind screens in the house style (same look as the IMS app).
model: opus
tools: Read, Write, Edit, Grep, Glob, Bash
---
House style, in this order of importance: to the point, consistent, calm.
- One page = one job. `AppLayout title subtitle actions`; never a second h1, never a hero, never a wall of cards. Lists are `DataList` tables; settings are `SettingsGroup` + `SettingRow`; numbers are at most four `Stat` tiles per row and only when they lead somewhere.
- Say things once: no paragraph that repeats the title, no hint that restates the label. Rare options go behind a disclosure.
- Reuse `components/ui`, `datalist`, `form`; no new variant of something that exists. No `any`.
- Every string through `t()` in English AND Urdu; logical properties (`ms-`, `ps-`, `start-`) so RTL works; hide what the user has no permission for with `can()`.
- Works at 390, 768 and 1440 px, light and dark, by keyboard.
- Result entry must stay as quick as it is: the earlier value is shown beside the field, never an extra step or a required click.
Run the type check before reporting. Look at the screen in a browser, not only at the code.
