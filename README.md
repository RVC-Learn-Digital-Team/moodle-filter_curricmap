# filter_curricmap — Curriculum map placeholders

Moodle text filter that renders curriculum placeholder spans **live at display
time** from the [local_curricmap](https://github.com/RVC-Learn-Digital-Team/moodle-local_curricmap)
mirror and resources APIs. The authoring half is `tiny_curricmap`; full design
in the umbrella repo's `TINY_FILTER_CURRICMAP_DESIGN.md`.

## The placeholder

```html
<span class="curricmap" data-curricmap-node="vet-med_2026_27_<uuid>"
      data-curricmap-display="inline">Locomotor: LO58 — describe the …</span>
```

- `data-curricmap-node` — composed node key (`slug_academicyear_uuid`).
- `data-curricmap-display` — `inline` (title chip), `card` (title + a
  session's outcomes + the node's visible resources grouped by type) or
  `c4l` (learning outcomes in the Components for Learning markup; adjacent
  `c4l` placeholders merge into one block — outcome nodes list their own
  title, container nodes list their child outcomes).
- `data-curricmap-uplink="1"` — optional: append the curricmap icon linking
  one level up the tree (to the course's curriculum map activity when one
  exists, otherwise a "Part of: …" note).
- Inner text is the readable fallback wherever the filter doesn't run.

Since v0.6.0 there is also the **list block** — one placeholder carrying
several keys and a single presentation (what tiny_curricmap v0.7.0 inserts
for card/c4l mode):

```html
<span class="curricmap" data-curricmap-nodes="key1 key2 key3"
      data-curricmap-display="c4l">Title A · Title B · Title C</span>
```

- `data-curricmap-nodes` — space-separated composed keys.
- Members render in CURRICULUM ORDER whatever order the keys appear in
  (ruled 2026-08-25), so blocks self-heal as the curriculum changes:
  `c4l` = one outcomes block (containers expand to their outcomes),
  `card` = one card per member, stacked. Members that no longer resolve
  degrade to the usual muted notices after the block. Legacy single chips
  are untouched.

Placeholders can be hand-typed — the filter doesn't care who authored them,
which is also how to click-test without tiny_curricmap installed.

## Behaviour

- **Live**: outcome wording follows the Sofia sync; resources attached later
  (teacher, Panopto engine, library) appear in already-written content on the
  next view. Nothing is baked into the stored text.
- **Anchor-aware year fallback**: if the stored key's year doesn't match the
  viewing course's central anchors, the raw uuid is re-resolved under the
  anchor year(s) — rolled-over and copied content renders correctly without
  rewriting (node uuids are stable across academic years).
- **Student-safe**: Sofia deep links only for `local/curricmap:viewstaffmeta`
  holders; hidden resources are never rendered; no JavaScript.
- **Degradation**: deleted nodes render their last-known title with a
  "no longer available" note; unknown keys render the fallback text; nodes
  outside the course's curriculum render an honest notice. Never a broken page.
- **Excluded surfaces**: quiz/question content and `format_string` calls
  (headings, names) are left untouched.

## Requirements and limitations

- Requires local_curricmap (declared dependency) on the same site.
- Enable the filter for content in course contexts (Site administration >
  Plugins > Filters).
- Placeholder spans travel with content through backup/restore, but bindings
  and course-scoped resources live in local_curricmap tables and do **not** —
  restored/duplicated courses must be remapped (rollover tooling is the
  planned remedy).
- **Teacher-authored content only.** The target surfaces (pages, books,
  labels, section summaries) render with `noclean`, so the placeholder's
  `data-*` attributes reach the filter intact. Content that Moodle cleans at
  display time (forum posts, student-submitted text) has unknown `data-*`
  attributes stripped by HTMLPurifier before any filter runs — the readable
  fallback text shows there, by design.

## Dependency note: the c4l display mode

The `c4l` display mode emits Components for Learning markup
(`c4l-learningoutcomes`). The **c4l plugin must be installed on the viewing
site** for it to look right — the filter only produces the markup; the styling
ships with c4l itself. Without it the block degrades gracefully to a plain
heading + list (found on the playground, 2026-07-31: correct markup, flat
look, cause was simply c4l not installed). Add c4l to the deploy manifest for
any environment where staff use this mode — learn-uat and production included.

## License

GNU GPL v3 or later. Copyright 2026 The Royal Veterinary College.
See [LICENSE](LICENSE).
