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

## Shared content mapping decision — 2026-11-12

Umbrella `MATCHING.md` §4.4 is authoritative; implementation belongs to
`local_curricmap` and is in progress on `next_steps`. Site administrators establish course affiliation;
both site and authorised course administrators map content, and course
administrators may overwrite existing central content mappings. Sessions and
outcomes may occur at multiple locations. Both entry points use one content
mapper with nested content previews and expand/collapse controls. Brian confirmed
on 2026-11-13: Show all reveals the hierarchy with text previews closed; Expand all
opens text too and becomes Collapse all. Show only top sections closes the
hierarchy but permits opening individual branches.

- [ ] Verify rendered curriculum links for nested content and multiple mapped locations
      after the shared mapper lands, including content mappings changed by either
      role. Reconcile affected consumers/tests if required; do not build a second
      mapper or treat plan propagation as completed implementation.

Consumer source review (2026-11-13): these consumers do not gate content links by
binding scope. TinyMCE uses the shared resolver, which now walks subsection parents;
filter/presenter reverse lookups already return multiple mapped locations.
No consumer code change was identified in this review. Runtime verification is
still pending the updated local plugin and the approved test environment.

## Sofia change reporting — agreed 2026-12-17

Full design in `moodle-local_curricmap/PLAN.md`, "Sofia change reporting". This
plugin changes first, because the proof of concept would otherwise report
breakage that has been agreed is not breakage.

- [ ] **Out-of-subtree content renders normally.** Authors may legitimately
      insert material from outside the course's own subtree, and a node Sofia
      moves between subtrees must keep working. `failure_html()` already holds
      the resolved live node and discards it; drop the `notincourse` state and
      retire its lang string.
- [ ] **Split the remaining failure state in two.** A null resolution today
      conflates "the mirror never knew this key" with "this node is
      soft-deleted". New strings: `contenterror` = "Sofia curriculum content
      error", `contentdeleted` = "Sofia curriculum content deleted".
- [ ] List blocks need no behaviour change: `render_list_block()` already
      renders what resolves in curriculum order and appends failures after the
      block, so a deleted member of a four-code block drops out of the list
      cleanly. Wording only.
- [ ] Inline chips take the message in place. They cannot vanish — the filter
      is handed one span and cannot see the punctuation around it, so removing
      one of "demonstrate [A], [B] and [C]" would leave ", and".

**Standing constraint: the filter never writes back to the stored field.** It
runs on output, on every page view, for every user including students.
Correcting content from there would fire off a student's page load and would
destroy the placeholder code the report needs in order to say "deleted".
Suppression is render-time only, so the text heals by itself if Sofia restores
the node or a sync wrongly soft-deleted it.
