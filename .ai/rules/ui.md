---
paths:
  - resources/js/components/ui/tabs.tsx
  - resources/js/components/ui/badge.tsx
  - resources/js/components/ui/sonner.tsx
  - 'resources/js/components/ui/{input,textarea,select,input-otp,combobox,input-group,code-editor}.tsx'
  - resources/js/components/ui/toast.tsx
  - resources/js/components/ui/button.tsx
  - resources/js/components/ui/sidebar.tsx
---

# Ui

## Preserve sliding TabsList variant
TabsList has a local `variant="sliding"` used by audiences and the email editor. Re-applying shadcn/ui (including preset apply) overwrites tabs.tsx and drops this variant. Re-merge the sliding indicator (ref + MutationObserver/ResizeObserver pill) and keep `z-10` plus transparent active background on TabsTrigger for the sliding variant.

## Keep tag color Badge variants
Badge has local color variants used by tags and status chips: success, info, purple, pink, rose, orange, teal, sky. shadcn apply/add resets badge.tsx to default/secondary/destructive/outline/ghost/link only. Re-merge those color variants after any regenerate.

## Keep original Badge style and variants
Do not replace Badge with the Vega pill style (rounded-4xl, h-5, solid primary). Keep the local inset-ring, rounded-md, px-2 py-1 look and the full variant set: default, secondary, destructive, outline, success, info, purple, pink, rose, orange, teal, sky, ghost, link. Each color variant has a Tailwind Plus dark treatment (`dark:bg-*-400/10`, matching text and inset-ring). shadcn apply/add overwrites this file.

## Input fields use a light zinc focus ring
Focus rings on input-like fields (Input, Textarea, Select trigger, InputOTP, Combobox chips, InputGroup, CodeEditor) use ring-zinc-200 in light mode and ring-zinc-800 in dark, not the default ring-ring/50. Keep the focus border as border-ring. shadcn add/apply restores ring-ring/50 — re-apply this after regenerating those files. Buttons, checkboxes, switches, and tabs stay on ring-ring/50.

## Keep solid colored toast icons
Toaster uses the hand-built solid icons in resources/js/components/icons/toast-status-icons.tsx, not Hugeicons stroke icons. Colors: success=text-success (green), info=text-info (blue), warning=text-warning (amber), error=text-destructive (red). shadcn add/apply overwrites toast.tsx and drops these; re-merge after any regenerate.

## Toasts use the collapsed Base UI stack
Notifications use the Base UI toast in resources/js/components/ui/toast.tsx (toast.add), not sonner. ToastList renders Toast.Root items directly (not Toast.Positioner). Keep limit at 5 and keep the app Toaster from @/components/ui/toast.

The viewport is a zero-height `fixed bottom-4 right-4` box with NO flex/gap; every Toast.Root is `absolute right-0 bottom-0 w-full`. Collapsed state clamps each root to `h-[var(--toast-frontmost-height,auto)]` and applies `scale(calc(1-(var(--toast-index)*0.05)))` + `translateY(calc(var(--toast-index)*-20%))` with `origin-bottom`, so rear toasts peek ~11/9/8px above the frontmost one. ToastContent hides rear text via `[&[data-behind]:not([data-expanded])]:opacity-0`. On `data-expanded` (viewport hovered or focused) roots go to `h-[var(--toast-height,auto)]`, `scale(1)` and `translateY(calc(-1*var(--toast-offset-y) - var(--toast-index)*12px))` — `--toast-offset-y` is the cumulative natural height of the toasts in front, so the 12px term supplies the gap.

Absolute positioning alone is NOT the bug: without the per-index scale/translate, height clamping, and `data-behind` fade, absolute roots all pin to bottom: 0 and overlap perfectly. All five pieces are required together. Base UI measures natural height by temporarily setting inline `height: auto`, so the class-driven clamp does not poison `--toast-height`. Verified on @base-ui/react 1.7.0.

shadcn add/apply overwrites toast.tsx — re-apply this and the solid status icons after any regenerate.

## Never pass a reusable id to toast.add
Base UI's `addToast` dedupes on `id`: if a non-ending toast with that id already exists it is *updated in place* and no second toast is added. `use-flash-toast.ts` used to pass `id: data.message`, so repeating an action (deleting subscribers one by one, all flashing "Subscriber permanently deleted.") collapsed into one toast and could never stack. Omit `id` and let Base UI generate one, unless you deliberately want an existing toast replaced (e.g. a loading toast you later resolve).

## Primary button is a flat ink pill
The Button `default` (primary) variant is flat: `bg-primary text-primary-foreground` with no drop shadow or inset highlight. Hover and active LIGHTEN toward the foreground colour (`hover:bg-[color-mix(in_oklch,var(--primary),var(--primary-foreground)_14%)]`, `active:` the same at 24%) because primary is ink and cannot darken further. Focus is a soft `focus-visible:ring-4 focus-visible:ring-primary/25` glow with `focus-visible:border-primary`.

The base `border border-transparent bg-clip-padding` stays. The outline variant is a transparent pill with a `border-foreground/20` edge that firms up to `/40` on hover. Every color is token-based, so dark mode and the subscribe-form brand overrides (`--subscribe-form-primary-*` mapped onto `--primary`) recolor hover, active and the focus glow automatically. shadcn add/apply overwrites button.tsx and drops all of it — re-merge after any regenerate.

## Buttons are fully round pills
Per the brand guide every Button size is `rounded-full`, set once on the base class; the small and icon sizes no longer carry their own `rounded-md`. Horizontal padding is wider than shadcn's so labels clear the curve: `px-4` default, `px-3.5` sm, `px-2.5` xs, `px-5` lg. Badges are NOT pills — they keep `rounded-md` (see the Badge rules). The dead `in-data-[slot=button-group]:rounded-md` classes were left as-is. shadcn add/apply resets button.tsx to `rounded-md` — re-apply after any regenerate.

## Primary buttons use the grainy surface
The Button default (primary) variant must include `relative grainy`, reusing the app.css feTurbulence overlay on top of the flat ink fill. Do not apply the grain to outline, secondary, ghost, destructive, or link variants. Covered by tests/Unit/GrainySidebarUiTest.php.

## Keep sliding indicator scroll-aware
Scrollable sliding TabsList instances must calculate the active pill's left offset with `triggerRect.left - listRect.left + list.scrollLeft`. Without the scroll offset, the pill drifts away from its trigger after horizontal scrolling on narrow screens.

## Sidebar trigger uses layout-align icons
SidebarTrigger shows Hugeicons LayoutAlignLeftIcon when the sidebar is expanded (open) and LayoutAlignRightIcon when it is collapsed (closed). Do not revert to PanelLeftIcon/PanelRightIcon.
