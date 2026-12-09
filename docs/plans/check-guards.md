# Two guard rails for `design-field:check`

Status: spec, 2026-12-09. Source: the Variflow Tokens trial (brain `decisions/variflow-ideas-for-design-field.md`). Tokens refuses a build that removes a scheme or variant content uses, and keeps renames as a map plus a rewrite. Its contrast check only warns by default, and text at 1.00:1 went live. Ours blocks.

`design-field:check` already gates deploys: it exits 1 on any warning or error. Both guards add findings to it, so a deploy that runs it stops on them.

## 1. Contrast that blocks

### What the plugin can and cannot know

A tone's choices are class strings. In constructor6 `tone` comes from `config/designtokens/accent.json`, one object per choice with a `bg` and a `text` part: `primary` is `bg-primary` + `text-primary-fg`, `tint` is `bg-primary/10` + `text-fg`, `gradient` is `bg-brand-gradient`.

The colour behind a class is three steps away:

1. Tailwind's `@theme` in `src/styles/app.css` maps `--color-primary` to `var(--brand-primary)`.
2. The brand file sets `--brand-primary: #4f46e5`.
3. The Style panel's generated CSS can override that brand colour per site at deploy time.

Some theme colours are computed in the browser (`oklch(from var(--brand-accent) min(l, 0.46) c h)`, `color-mix()`). Others carry alpha (`/10`), and some are gradients.

The plugin cannot resolve that chain without a CSS engine. A headless browser at check time would need Chrome in every deploy. So **the site declares the colours**, the way constructor6's config already reads its brand files for the swatches.

### Configuration

```php
// config/craft/design-field.php
'colors' => [
    'bg' => '#ffffff', 'fg' => '#111827', 'surface' => '#f1f5f9',
    'primary' => '#4f46e5', 'primary-fg' => 'white', 'accent' => '#0ea5e9',
    'brand-gradient' => ['#4f46e5', '#0ea5e9'],   // a gradient: every stop is checked
],
'pageColors' => ['fill' => 'bg', 'text' => 'fg'],  // under see-through fills; text where a choice sets none
'colorSchemes' => ['dark' => ['bg' => '#0b1020', 'fg' => '#f1f5f9']], // optional, each replaces some colours

'groups' => [
    'tone' => ['tokens' => 'accent', 'contrast' => true],
    'button' => ['tokens' => 'button', 'contrast' => ['pairs' => [['label', 'fill']]]],
    'heroTone' => ['tokens' => 'accent', 'contrast' => ['large' => true, 'skip' => ['photo']]],
],
```

- **`colors`**: colour name to value. A value is `#rgb`, `#rgba`, `#rrggbb` or `#rrggbbaa`, `rgb()`/`rgba()`, `oklch()` (Tailwind 4's palette), `white`, `black`, `transparent`, another name in the map, or a list of these (a gradient's stops).
- **`contrast` on a group** opts it in. Groups without it are not checked, so a plugin update alone does not turn a deploy red.
  - `true` means the choice's text colour on its fill, read from all its classes.
  - `pairs` names token parts instead, as `[text part, fill part]`, for choices with more than one pair: a button's label on its fill.
  - `large: true` sets the minimum to 3:1 (large text) instead of 4.5:1.
  - `skip` lists choices that are not checked (a photo behind the text). They are listed in the check's note.
- **Reading a class**: the fill is the `bg-{name}` class, the text the `text-{name}` class, with `/NN` as alpha. `bg-[#123456]` is read too. Classes with a variant (`hover:`, `dark:`, `md:`) are states and are not read. `text-lg` or `text-center` is no colour and is passed over.
- **See-through and gradients**: an alpha fill is laid over the page fill, and alpha text over the result. A gradient counts by its worst stop. A choice without a fill sits on the page fill; one without a text colour uses the page text. `pageColors` defaults to a white fill and black text.
- **Schemes**: the base `colors` are checked first, then each scheme with its colours on top. Findings name the scheme.

### Findings (all errors, so the check exits 1)

- `Contrast: Section tone, “Brand tint”: text-fg on bg-primary/10 is 3.21:1, below 4.5:1.` (`(dark)` before the colon for a scheme)
- `Contrast: Section tone, “Brand gradient”: bg-brand-gradient has no colour in “colors”.` A pair that cannot be resolved fails. It never passes in silence.
- A colour value that does not parse, and a `contrast` setting of the wrong shape, are errors in the check. Neither stops the configuration from building, so a typo in a setting the pages do not use never takes the site down.
- One note when anything was checked: `Contrast checked: 12 choices in 2 options, 1 scheme (3 skipped).`

The ratio is WCAG 2's relative luminance, compared unrounded: `#767676` on white passes 4.5 (4.54), `#777777` fails (4.48).

The contrast check is configuration only, so it also shows on the settings page's check.

## 2. Stored choices that are gone, and renames

### What goes wrong today

A stored key that is no longer a choice resolves to the group's default (`Group::token()`). The page silently changes. The field's validation then refuses every save of that element ("“brand” is not an option of Tone"). A save without validation writes the default over the key. `design-field:usage` cannot see any of this: it counts resolved keys, so a gone key shows as the default.

### The finding

`design-field:check` scans every stored Design value and reports each key that its option no longer offers (`DesignValue::invalid()`, aliases followed):

> `Section tone: “brand” is stored in 3 blocks (Hero 2, Call to action 1) but is no longer a choice. Restore it, or rename it in “renames” and run design-field:rename --apply.`

Errors, so the check exits 1. One line per option and key, blocks named as `check` names them (the entry type's name, or the plugin element's).

**The scan.** It covers every field layout that holds a Design field (`Fields::findFieldUsages`), so entries, nested entries and plugin elements. It reads every site's row, so a key stored on one site only is found. It covers drafts, which are content an editor will publish, and leaves out revisions, which are history. Blocks in a page's draft are read as well: a nested-element query that names no field or owner does not filter by its owner, and the note counts them as drafts. The blocks of a page's revision are revisions themselves, so they stay out. Counts are elements, not site rows.

The scan runs only in the console command. The settings page calls `Health::check()` on each load, and reading every element is too slow for that (the reason `CountUsage` is a queue job).

**Not findings:**

- keys of options the block's profile does not show (they are kept on purpose, so switching profiles loses nothing);
- `auto` and empty keys.

### Renames

```php
'renames' => [
    'tone' => ['brand' => 'primary'],   // option => [old choice => new choice]
],
```

- `renames` is the site-wide spelling of each group's existing `aliases`. The registry adds `renames[group]` to the aliases of every definition of that group: shared, per-profile, profile-local. So once the config is deployed, pages render the new choice and the check passes, before any rewrite. One behaviour, two places to write it. `aliases` stays as it is.
- `check` notes (info, not failing) how many blocks still store an old key, so you know when a rename can go: `Section tone: 3 blocks still store “brand”, read as “primary”. design-field:rename --apply rewrites them.`
- `check` errors on a rename that does nothing: its new key is no choice of the option, or its old key still is one wherever the new key is. An option that blocks each define for themselves (`variant` in two profiles) has one definition per block, so a rename passes when any of them offers the new key and no longer the old one.

### `design-field:rename`

- **Dry run by default**: per option and rename, how many blocks would change, by block.
- **`--apply`** writes them. It loads each element with a renamed key in its stored map, for each site row and each draft, and saves it. The field stores resolved keys, so an aliased key is saved as the new key. Keys of options outside the profile are kept as they were.
- An element that also holds a key that is gone is **skipped and listed**. Saving it would either be refused or write the default over that key. Fix that key first: restore it, or add a rename.
- Both `renames` and `aliases` count as renames. Exit code 1 when `--apply` skipped or failed to save anything.

## Out of scope

- Renaming an option itself (`accentToken` to `tone`); removing an option from a profile while blocks hold a non-default choice in it. Both are listed for a later round.
- Reading colours out of the built CSS or a DTCG token file (idea 1 in the brain note).
- Revisions: restoring one from before a rename brings the old key back. While the rename stays, it reads right. Once it is gone, the next `check` reports it.

## Tests (PHPUnit; this repo has no Pest)

Each test fails on the old code first.

- **Unit, `Contrast` helper:** parsing each colour form; `#767676`/`#777777` on white; alpha laid over the page; the worst gradient stop; `oklch`; a class with a variant skipped; `text-lg` passed over; an unresolved pair.
- **Feature, `design-field:check`:** exit code 1 and the message for a low-contrast choice, an unresolved one and a scheme; exit 0 for a passing config; exit 1 and option, block and count for a gone key; exit 0 with the info line when a rename covers it; exit 1 for a rename that does nothing.
- **Feature, `design-field:rename`:** the dry run changes nothing. `--apply` rewrites the raw stored content (asserted on `elements_sites.content` with the rename taken out of the config, since `keys()` would show the new key through the alias anyway), covers a draft and a second site, and skips an element that also holds a gone key.
- **Feature, nested blocks:** a page builder block whose page has a revision storing the gone key and a draft adding a block with it: only the draft's block is reported (as a draft), and `--apply` rewrites it.
- **Feature, per-block option:** a `variant` rename that works for one profile passes, one that works for none fails.
