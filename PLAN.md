# filter_curricmap — plan

Design source of truth: umbrella `TINY_FILTER_CURRICMAP_DESIGN.md` (agreed
2026-07-14/15). This plugin is the display half; `tiny_curricmap` authors the
placeholders.

## v0.1.0 (built, awaiting push + click-test)

- [x] Text filter (Moodle 4.5 `classes/text_filter.php` style) replacing
      `data-curricmap-node` spans: inline + card display modes
- [x] Anchor-aware year fallback (composed key first, then raw uuid under the
      course's anchor years); in-course check via anchor path membership
- [x] Student-safe rendering: Sofia deep link only for viewstaffmeta; hidden
      resources excluded (visible flag, local_curricmap v0.15.0); resources
      grouped by type, named links, new-tab
- [x] Degradation: deleted → last-known title + notice; unknown → fallback
      text + notice; wrong-course → honest notice; format_string and
      quiz/question contexts untouched
- [x] Up-one-level option (`data-curricmap-uplink="1"`): curricmap icon
      linking to the course's first visible mod_curricmap instance, else a
      "Part of: parent" note
- [x] PHPUnit suite (seeded mini-mirror, no Sofia dependency); CI matching the
      suite pattern (extra-plugins local_curricmap)

## v0.1.1 (built, awaiting push)

- [x] reset_caches() on the filter class + setUp call in the tests: the
      per-request static node/anchor caches outlive PHPUnit's database reset,
      so a node soft-deleted in one test rendered live from another test's
      cache (found by the first full-suite run on the playground; the test
      passes in isolation, proving the cross-test leak). Correct per-request
      behaviour in web rendering is unchanged.

## v0.2.0 (built, awaiting push)

- [x] C4L learning outcomes display (Brian, 2026-07-23 — multiple outcome
      placeholders rendered run-on with no breaks; BVetMed Y1 hand-authors
      the c4l component for a better student render): display="c4l"
      placeholders render the Components for Learning markup
      (div.c4l-learningoutcomes / h6 title / ul li with the 0.9375rem span)
      exactly as that course authors it, and ADJACENT c4l placeholders
      (only whitespace, &nbsp; or <br> between) merge into ONE block, one
      li per outcome. An outcome node contributes its own title; a
      container node (session/strand) contributes its child outcomes, so
      the block stays live as Sofia changes. Unresolvable chips keep their
      muted notices after the block. Known edges: c4l chips in separate
      paragraphs make separate blocks (each with its own heading); a
      container with no child outcomes contributes nothing, so an
      all-empty run renders nothing; block styling relies on the site's
      existing c4l CSS.

## Next

- [ ] Click-test round on the playground (hand-typed placeholders in a page /
      book / label / section summary) — expect wording + styling rulings
- [ ] Uplink target refinement (Brian, 2026-07-16, after first live render —
      "Part of: Alimentary" showed unlinked): when the PARENT node is mapped
      to a Moodle location in this course (course / section / module /
      chapter — reverse lookup via bindings::for_node), link the uplink
      there; a mod_curricmap presenter scoped to the parent (M4 deep link)
      is the other candidate target where one exists. Current fallback
      (plain "Part of:" text) stays for unmapped parents
- [ ] Card mode: consider rendering node description (needs an HTML-safety
      ruling on Sofia description content)
- [ ] Consume tiny_curricmap-authored placeholders once tiny ships (same
      markup — no changes expected)
- [ ] Behat pass alongside the suite's hardening milestone
