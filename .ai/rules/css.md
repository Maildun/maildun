---
paths:
  - resources/css/app.css
---

# Css

## Primary is brand ink, not blue
The app follows the Maildun brand guide: paper `--background: #faf9f8`, ink `--foreground`/`--primary: #0a0a0c` with `--primary-foreground: #ffffff`, line `--border: #e6e1de`, mute `--muted-foreground: #706c76`. Dark mode inverts to `--background: #131215` and `--primary: #f4f2f0`. Do not bring back the blue primary. shadcn apply resets these to its neutral theme — restore the brand hexes after any preset/theme regenerate. Also keep --success (mint), --info (sky), --warning (butter) and the Laravel @source paths. Covered by tests/Unit/CssThemeTest.php.

## Muted is the warm soft neutral
Light-mode --muted, --secondary and --accent are `#f2efed` (the brand's soft panel colour), a step below the paper background so hover fills and card shells read on both paper and white. Dark-mode --muted is `#232126`, a step above `--card: #1c1b1f`. shadcn apply resets them to cold greys — restore after any regenerate.

## No resting drop shadows
`--shadow-2xs` and `--shadow-xs` are zeroed in `@theme`, so every `shadow-xs` on inputs, cards and buttons renders flat. Leave the class names in components; elevation for floating layers (menus, dialogs, toasts) still comes from `shadow-sm` and up.

## Inverted surface swaps primary too
`inverted-surface` overrides `--primary`/`--primary-foreground` along with the background tokens. Primary is ink, so without that a primary button inside the bulk selection bar would be ink on ink.
