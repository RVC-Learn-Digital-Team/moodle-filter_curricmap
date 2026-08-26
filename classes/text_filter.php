<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace filter_curricmap;

use local_curricmap\api\bindings;
use local_curricmap\api\curriculum;
use local_curricmap\api\resources;

/**
 * Renders curriculum placeholder spans live at display time.
 *
 * A placeholder is authored (by tiny_curricmap or by hand) as
 *   <span class="curricmap" data-curricmap-node="slug_year_uuid"
 *         data-curricmap-display="inline">fallback text</span>
 * and replaced here with the node's current title, outcome text and visible
 * resources from the local_curricmap mirror. Display "c4l" renders learning
 * outcomes in the Components for Learning markup, and adjacent c4l
 * placeholders merge into one block. Rendering is student-safe: Sofia
 * deep links appear only for viewstaffmeta holders. Year resolution is
 * anchor-aware — when the stored key's year does not match the viewing
 * course's anchors, the raw uuid is re-resolved under the anchor years, so
 * rolled-over and copied content self-heals without rewriting.
 *
 * @package   filter_curricmap
 * @copyright 2026 The Royal Veterinary College
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class text_filter extends \core_filters\text_filter {
    /** @var string Placeholder span pattern (fallback text is plain, no nested markup). */
    const PATTERN = '~<span\b([^>]*\bdata-curricmap-node="[^"]*"[^>]*)>(.*?)</span>~is';

    /** @var string One LIST BLOCK span: data-curricmap-nodes (plural) carries several keys. */
    const LISTPATTERN = '~<span\b([^>]*\bdata-curricmap-nodes="[^"]*"[^>]*)>(.*?)</span>~is';

    /** @var string One placeholder span carrying display="c4l". */
    const C4LCHIP = '<span\b(?=[^>]*\bdata-curricmap-node=")[^>]*\bdata-curricmap-display="c4l"[^>]*>.*?</span>';

    /** @var string A run of adjacent c4l placeholders (whitespace or line breaks between), merged into one block. */
    const C4LRUN = '~' . self::C4LCHIP . '(?:(?:\s|&nbsp;|<br\s*/?>)*' . self::C4LCHIP . ')*~is';

    /** @var array Per-request node cache, composed key => node record or null. */
    protected static $nodecache = [];

    /** @var array Per-request anchor cache, courseid => node records. */
    protected static $anchorcache = [];

    /**
     * Drop the per-request caches (needed between unit tests, where statics
     * outlive the database reset).
     */
    public static function reset_caches(): void {
        self::$nodecache = [];
        self::$anchorcache = [];
    }

    /**
     * Replace placeholder spans with live renders.
     *
     * @param string $text Text to filter.
     * @param array $options Filter options.
     * @return string
     */
    public function filter($text, array $options = []) {
        if (!is_string($text) || $text === '') {
            return $text;
        }
        if (stripos($text, 'data-curricmap-node') === false) {
            return $text;
        }
        if (!isset($options['originalformat'])) {
            // Called via format_string (headings, names): leave the fallback text.
            return $text;
        }
        if (!class_exists(curriculum::class)) {
            // The local plugin is gone: degrade to the readable fallback text.
            return $text;
        }
        if ($this->is_excluded_context()) {
            return $text;
        }
        $text = preg_replace_callback(
            self::LISTPATTERN,
            fn(array $match) => $this->render_list_block($match[1], $match[2]),
            $text
        );
        $text = preg_replace_callback(
            self::C4LRUN,
            fn(array $match) => $this->render_c4l_run($match[0]),
            $text
        );
        return preg_replace_callback(
            self::PATTERN,
            fn(array $match) => $this->render_placeholder($match[1], $match[2]),
            $text
        );
    }

    /**
     * Render one multi-key LIST BLOCK (data-curricmap-nodes): a single
     * editing unit carrying several composed keys and ONE presentation,
     * inserted by tiny_curricmap for card/c4l mode since its v0.7.0.
     * Members render in CURRICULUM ORDER whatever order they were picked in
     * (ruled 2026-08-25), so blocks self-heal as the curriculum changes.
     * Members that no longer resolve degrade to the usual muted notices
     * after the block; legacy single chips are untouched by this path.
     *
     * @param string $attributes The span tag's attribute string.
     * @param string $fallback The span's inner fallback text (joined titles).
     * @return string
     */
    protected function render_list_block(string $attributes, string $fallback): string {
        $keys = preg_split('/\s+/', $this->attribute($attributes, 'nodes'), -1, PREG_SPLIT_NO_EMPTY);
        $display = $this->attribute($attributes, 'display') ?: 'card';
        $uplink = $this->attribute($attributes, 'uplink') === '1';
        $children = $this->attribute($attributes, 'children') ?: 'none';
        $courseid = $this->courseid();

        $nodes = [];
        $notices = [];
        foreach ($keys as $key) {
            $resolved = $this->resolve_node($key, $courseid);
            // Per-member failures fall back to the mirror's last-known title
            // (failure_html prefers it); the raw key only shows when the
            // mirror never knew the node at all.
            $failure = $this->failure_html($resolved, $key);
            if ($failure !== null) {
                $notices[] = $failure;
                continue;
            }
            $nodes[$resolved['node']->uuid] = $resolved['node'];
        }
        $nodes = $this->tree_sort(array_values($nodes));
        if (!$nodes) {
            return implode(' ', $notices);
        }

        if ($display === 'c4l') {
            $entries = array_map(fn($node) => ['node' => $node, 'uplink' => $uplink], $nodes);
            $items = $this->collect_c4l_items($entries);
            return $this->c4l_block_html($items) . implode(' ', $notices);
        }
        // Card (and anything unexpected degrades to card): one card per
        // member, stacked, block-level options applied to each.
        $out = '';
        foreach ($nodes as $node) {
            $out .= $this->render_card($node, $courseid, $uplink, $children);
        }
        return $out . implode(' ', $notices);
    }

    /**
     * Sort nodes into curriculum (tree) order: sibling sortorder at every
     * level of the path, node id as the tiebreak.
     *
     * @param \stdClass[] $nodes Node records.
     * @return \stdClass[]
     */
    protected function tree_sort(array $nodes): array {
        global $DB;
        $ancestorids = [];
        foreach ($nodes as $node) {
            foreach (array_filter(array_map('intval', explode('/', (string) $node->path))) as $id) {
                $ancestorids[$id] = $id;
            }
        }
        $orders = [];
        if ($ancestorids) {
            [$insql, $params] = $DB->get_in_or_equal(array_values($ancestorids), SQL_PARAMS_NAMED);
            $sql = "SELECT id, sortorder FROM {local_curricmap_node} WHERE id $insql";
            $orders = $DB->get_records_sql_menu($sql, $params);
        }
        $sortkeys = [];
        foreach ($nodes as $index => $node) {
            $key = [];
            foreach (array_filter(array_map('intval', explode('/', (string) $node->path))) as $id) {
                $key[] = (int) ($orders[$id] ?? 0);
                $key[] = $id;
            }
            $sortkeys[$index] = $key;
        }
        $indexes = array_keys($nodes);
        usort($indexes, function (int $a, int $b) use ($sortkeys): int {
            $keya = $sortkeys[$a];
            $keyb = $sortkeys[$b];
            $shared = min(count($keya), count($keyb));
            for ($i = 0; $i < $shared; $i++) {
                if ($keya[$i] !== $keyb[$i]) {
                    return $keya[$i] <=> $keyb[$i];
                }
            }
            return count($keya) <=> count($keyb);
        });
        return array_map(fn($index) => $nodes[$index], $indexes);
    }

    /**
     * Quiz and question-engine content never renders placeholders.
     *
     * @return bool
     */
    protected function is_excluded_context(): bool {
        if (!($this->context instanceof \context_module)) {
            return false;
        }
        $coursecontext = $this->context->get_course_context(false);
        if (!$coursecontext) {
            return false;
        }
        $modinfo = get_fast_modinfo($coursecontext->instanceid);
        $cm = $modinfo->cms[$this->context->instanceid] ?? null;
        return $cm && $cm->modname === 'quiz';
    }

    /**
     * Render one placeholder from its span attributes and fallback text.
     *
     * @param string $attributes The span tag's attribute string.
     * @param string $fallback The span's inner fallback text.
     * @return string
     */
    protected function render_placeholder(string $attributes, string $fallback): string {
        $key = $this->attribute($attributes, 'node');
        $display = $this->attribute($attributes, 'display') ?: 'inline';
        $uplink = $this->attribute($attributes, 'uplink') === '1';

        $courseid = $this->courseid();
        $resolved = $this->resolve_node($key, $courseid);
        $failure = $this->failure_html($resolved, $fallback);
        if ($failure !== null) {
            return $failure;
        }

        $node = $resolved['node'];
        $children = $this->attribute($attributes, 'children') ?: 'none';
        if ($display === 'card') {
            return $this->render_card($node, $courseid, $uplink, $children);
        }
        return $this->render_inline($node, $uplink) . $this->children_html($node, $children);
    }

    /**
     * One level of a node's children, per the chip's children state.
     *
     * States (data-curricmap-children): none (default - nothing), list (a
     * plain list), collapsed (a closed details), expanded (an open details).
     * One level ONLY, ruled 2026-07-31: a teacher wanting deeper drops a
     * second chip on the deeper node. Role `other` is excluded - it is the
     * consumer-hidden bucket everywhere else too.
     *
     * @param \stdClass $node Node record.
     * @param string $state Children state from the chip.
     * @return string Empty for state none or a childless node.
     */
    protected function children_html(\stdClass $node, string $state): string {
        if (!in_array($state, ['list', 'collapsed', 'expanded'], true)) {
            return '';
        }
        $children = array_filter(
            curriculum::children($node->uuid),
            fn($child) => $child->role !== 'other'
        );
        if (!$children) {
            return '';
        }
        $items = '';
        foreach ($children as $child) {
            $role = \html_writer::span(s($child->role), 'curricmap-childrole text-muted small ml-1 ms-1');
            $items .= \html_writer::tag('li', $this->title_html($child) . ' ' . $role);
        }
        $list = \html_writer::tag('ul', $items, ['class' => 'curricmap-children']);
        if ($state === 'list') {
            return \html_writer::div($list, 'curricmap-children-wrap');
        }
        $summary = \html_writer::tag('summary', get_string('childnodes', 'filter_curricmap'));
        $attrs = ['class' => 'curricmap-children-wrap'];
        if ($state === 'expanded') {
            $attrs['open'] = 'open';
        }
        return \html_writer::tag('details', $summary . $list, $attrs);
    }

    /**
     * The muted notice for a placeholder that did not resolve to an
     * in-course node, or null when it did.
     *
     * @param array $resolved resolve_node() result.
     * @param string $fallback The span's inner fallback text.
     * @return string|null
     */
    protected function failure_html(array $resolved, string $fallback): ?string {
        if ($resolved['node'] === null) {
            $title = $resolved['lastknown'] ?? trim(html_to_text($fallback, 0, false));
            return \html_writer::span(
                get_string('notavailable', 'filter_curricmap', s($title)),
                'curricmap-unavailable text-muted'
            );
        }
        if (!$resolved['incourse']) {
            return \html_writer::span(
                get_string('notincourse', 'filter_curricmap', s($resolved['node']->title)),
                'curricmap-unavailable text-muted'
            );
        }
        return null;
    }

    /**
     * Render a run of adjacent c4l placeholders as ONE Components for
     * Learning outcomes block, matching the markup the c4l plugin authors.
     *
     * An outcome node contributes its own title as a list item; a container
     * node (session or strand) contributes its child outcomes, so the block
     * stays live as the curriculum changes. Chips that do not resolve keep
     * their usual muted notices, appended after the block.
     *
     * @param string $run The matched run of placeholder spans.
     * @return string
     */
    protected function render_c4l_run(string $run): string {
        $courseid = $this->courseid();
        // Items keyed by node uuid: a container chip expands to its outcome
        // children, and the SAME outcomes are often also inserted as chips of
        // their own - without the keying they listed twice (found on a
        // 3-chip run, 2026-07-31). The uplink flag ORs across contributors,
        // and each item's icon renders ON ITS OWN LIST ITEM, walking up from
        // that item's node - not pooled in a row after the block.
        $entries = [];
        $notices = [];
        preg_match_all(self::PATTERN, $run, $chips, PREG_SET_ORDER);
        foreach ($chips as $chip) {
            $resolved = $this->resolve_node($this->attribute($chip[1], 'node'), $courseid);
            $failure = $this->failure_html($resolved, $chip[2]);
            if ($failure !== null) {
                $notices[] = $failure;
                continue;
            }
            $entries[] = [
                'node' => $resolved['node'],
                'uplink' => $this->attribute($chip[1], 'uplink') === '1',
            ];
        }
        $items = $this->collect_c4l_items($entries);
        return $this->c4l_block_html($items) . implode(' ', $notices);
    }

    /**
     * Build the c4l outcome items from (node, uplink) entries: an outcome
     * node contributes itself, a container contributes its child outcomes,
     * keyed by uuid so duplicates merge (uplink ORs across contributors).
     *
     * @param array[] $entries [{node, uplink}] contributors.
     * @return array[] Items keyed by outcome uuid: {node, uplink}.
     */
    protected function collect_c4l_items(array $entries): array {
        $items = [];
        foreach ($entries as $entry) {
            $node = $entry['node'];
            $uplink = $entry['uplink'];
            if (in_array($node->role, ['strandoutcome', 'sessionoutcome', 'programmeoutcome'])) {
                $items[$node->uuid] = [
                    'node' => $node,
                    'uplink' => $uplink || !empty($items[$node->uuid]['uplink']),
                ];
                continue;
            }
            foreach (curriculum::children($node->uuid, ['strandoutcome', 'sessionoutcome']) as $outcome) {
                $items[$outcome->uuid] = [
                    'node' => $outcome,
                    'uplink' => $uplink || !empty($items[$outcome->uuid]['uplink']),
                ];
            }
        }
        return $items;
    }

    /**
     * Emit one Components for Learning outcomes block from collected items,
     * matching the markup the c4l plugin authors. Empty items = empty string.
     *
     * @param array[] $items From collect_c4l_items().
     * @return string
     */
    protected function c4l_block_html(array $items): string {
        if (!$items) {
            return '';
        }
        $list = '';
        foreach ($items as $item) {
            $icon = $item['uplink'] ? $this->uplink_html($item['node']) : '';
            $list .= \html_writer::tag(
                'li',
                \html_writer::tag('span', s($item['node']->title), ['style' => 'font-size: 0.9375rem;'])
                    . $icon
            );
        }
        $title = \html_writer::tag(
            'h6',
            get_string('learningoutcomes', 'filter_curricmap'),
            ['class' => 'c4l-learningoutcomes-title']
        );
        $list = \html_writer::tag('ul', $list, ['class' => 'c4l-learningoutcomes-list']);
        return \html_writer::div($title . $list, 'c4l-learningoutcomes');
    }

    /**
     * Extract one data-curricmap-* attribute value from a span's attributes.
     *
     * @param string $attributes The span tag's attribute string.
     * @param string $name Attribute suffix: node, display or uplink.
     * @return string Empty when absent.
     */
    protected function attribute(string $attributes, string $name): string {
        if (preg_match('~\bdata-curricmap-' . $name . '="([^"]*)"~i', $attributes, $match)) {
            return trim($match[1]);
        }
        return '';
    }

    /**
     * The viewing course id, or null outside course contexts.
     *
     * @return int|null
     */
    protected function courseid(): ?int {
        $coursecontext = $this->context ? $this->context->get_course_context(false) : false;
        return $coursecontext ? (int) $coursecontext->instanceid : null;
    }

    /**
     * Resolve a composed key anchor-aware.
     *
     * Candidates are tried in order: the key as written, then the raw uuid
     * recomposed under each of the course's anchor years. The first live node
     * that belongs to the course's curriculum wins.
     *
     * @param string $key Composed node key from the placeholder.
     * @param int|null $courseid Viewing course id.
     * @return array node (live, in-course or null), incourse flag, lastknown title.
     */
    protected function resolve_node(string $key, ?int $courseid): array {
        $anchors = $courseid !== null ? $this->anchors($courseid) : [];

        $candidates = [$key];
        $uuid = $this->raw_uuid($key);
        foreach ($anchors as $anchor) {
            $prefix = $this->key_prefix($anchor->uuid);
            if ($uuid !== null && $prefix !== null) {
                $candidates[] = $prefix . '_' . $uuid;
            }
        }

        $outofcourse = null;
        $lastknown = null;
        foreach (array_unique($candidates) as $candidate) {
            $node = $this->node($candidate);
            if (!$node) {
                continue;
            }
            if (!empty($node->deleted)) {
                $lastknown = $lastknown ?? $node->title;
                continue;
            }
            if ($this->in_course($node, $anchors)) {
                return ['node' => $node, 'incourse' => true, 'lastknown' => null];
            }
            $outofcourse = $outofcourse ?? $node;
        }
        if ($outofcourse) {
            return ['node' => $outofcourse, 'incourse' => false, 'lastknown' => null];
        }
        return ['node' => null, 'incourse' => false, 'lastknown' => $lastknown];
    }

    /**
     * Whether a node sits within the course's anchored curriculum.
     *
     * Courses without anchors have nothing to check against — render.
     *
     * @param \stdClass $node Node record.
     * @param \stdClass[] $anchors The course's anchor nodes.
     * @return bool
     */
    protected function in_course(\stdClass $node, array $anchors): bool {
        if (!$anchors) {
            return true;
        }
        foreach ($anchors as $anchor) {
            if ((int) $node->id === (int) $anchor->id) {
                return true;
            }
            if ($node->path && strpos($node->path, '/' . $anchor->id . '/') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * The trailing raw uuid of a composed key, or null when unparseable.
     *
     * @param string $key Composed node key.
     * @return string|null
     */
    protected function raw_uuid(string $key): ?string {
        if (preg_match('~([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$~i', $key, $match)) {
            return $match[1];
        }
        return null;
    }

    /**
     * The slug+year prefix of a composed key, or null when unparseable.
     *
     * @param string $key Composed node key.
     * @return string|null
     */
    protected function key_prefix(string $key): ?string {
        $uuid = $this->raw_uuid($key);
        if ($uuid === null || strlen($key) <= strlen($uuid) + 1) {
            return null;
        }
        return substr($key, 0, -(strlen($uuid) + 1));
    }

    /**
     * Cached node lookup (includes soft-deleted rows, flagged).
     *
     * @param string $key Composed node key.
     * @return \stdClass|null
     */
    protected function node(string $key): ?\stdClass {
        if (!array_key_exists($key, self::$nodecache)) {
            self::$nodecache[$key] = $key === '' ? null : curriculum::node($key);
        }
        return self::$nodecache[$key];
    }

    /**
     * Cached course anchors.
     *
     * @param int $courseid Course id.
     * @return \stdClass[]
     */
    protected function anchors(int $courseid): array {
        if (!array_key_exists($courseid, self::$anchorcache)) {
            self::$anchorcache[$courseid] = bindings::anchors($courseid);
        }
        return self::$anchorcache[$courseid];
    }

    /**
     * Inline render: the node title, Sofia-linked for staff.
     *
     * @param \stdClass $node Node record.
     * @param bool $uplink Whether to append the up-one-level link.
     * @return string
     */
    protected function render_inline(\stdClass $node, bool $uplink): string {
        return \html_writer::span(
            $this->title_html($node) . ($uplink ? $this->uplink_html($node) : ''),
            'curricmap-inline'
        );
    }

    /**
     * Card render: title, a session's outcomes, and the node's visible
     * resources grouped by type.
     *
     * @param \stdClass $node Node record.
     * @param int|null $courseid Viewing course id (merges course-scoped resources).
     * @param bool $uplink Whether to append the up-one-level link.
     * @return string
     */
    protected function render_card(\stdClass $node, ?int $courseid, bool $uplink, string $children = 'none'): string {
        $head = $this->title_html($node);
        if (!empty($node->code)) {
            $head .= ' ' . \html_writer::span(s($node->code), 'curricmap-code text-muted');
        }
        if ($uplink) {
            $head .= $this->uplink_html($node);
        }
        $out = \html_writer::div($head, 'curricmap-card-head');

        $outcomes = curriculum::children($node->uuid, ['strandoutcome', 'sessionoutcome']);
        if ($outcomes) {
            $items = '';
            foreach ($outcomes as $outcome) {
                $items .= \html_writer::tag('li', s($outcome->title));
            }
            $out .= \html_writer::tag('ul', $items, ['class' => 'curricmap-card-outcomes']);
        }

        $out .= $this->children_html($node, $children);
        $out .= $this->resources_html($node, $courseid);
        return \html_writer::div($out, 'curricmap-card');
    }

    /**
     * The node title — a Sofia deep link for viewstaffmeta holders, plain
     * text for everyone else.
     *
     * @param \stdClass $node Node record.
     * @return string
     */
    protected function title_html(\stdClass $node): string {
        $title = s($node->title);
        $isstaff = $this->context && has_capability('local/curricmap:viewstaffmeta', $this->context);
        if ($isstaff && !empty($node->sofiaurl)) {
            return \html_writer::link(
                $node->sofiaurl,
                $title,
                ['class' => 'curricmap-title', 'target' => '_blank', 'rel' => 'noopener']
            );
        }
        return \html_writer::span($title, 'curricmap-title');
    }

    /**
     * The node's visible resources (institutional + this course's own),
     * grouped by type.
     *
     * @param \stdClass $node Node record.
     * @param int|null $courseid Viewing course id.
     * @return string Empty when the node has no visible resources.
     */
    protected function resources_html(\stdClass $node, ?int $courseid): string {
        if (!\local_curricmap\api\resources::enabled()) {
            // Site master switch (Support resource linking) is off.
            return '';
        }
        $bytype = [];
        foreach (resources::for_node($node->uuid, $courseid) as $resource) {
            $bytype[$resource->type][] = $resource;
        }
        if (!$bytype) {
            return '';
        }
        $out = '';
        foreach ($bytype as $type => $rows) {
            $items = '';
            foreach ($rows as $resource) {
                $link = \html_writer::link(
                    $resource->url,
                    s($resource->label),
                    ['target' => '_blank', 'rel' => 'noopener']
                );
                $items .= \html_writer::tag('li', $link);
            }
            $group = \html_writer::span(s($type), 'curricmap-restype');
            $group .= \html_writer::tag('ul', $items);
            $out .= \html_writer::div($group, 'curricmap-resgroup');
        }
        return \html_writer::div($out, 'curricmap-card-resources');
    }

    /**
     * The up-one-level link: the curricmap icon pointing at the course's
     * curriculum map activity, labelled with the parent node. Falls back to a
     * plain "Part of" note when the course has no map activity to land on.
     *
     * @param \stdClass $node Node record.
     * @return string Empty when the node has no live parent.
     */
    protected function uplink_html(\stdClass $node): string {
        global $OUTPUT;
        $parent = curriculum::parent($node->uuid);
        if (!$parent || !empty($parent->deleted)) {
            return '';
        }
        // The uplink walks UP the curriculum graph to the nearest ancestor
        // that is MAPPED somewhere in this Moodle course, and links THERE -
        // never to Sofia (ruling 2026-07-31: up one, up two if up one is not
        // mapped, and so on; the course anchor is itself a course-grain
        // binding, so an anchored course always terminates at its own start).
        $courseid = $this->courseid();
        $ancestor = $parent;
        $url = null;
        $label = get_string('partof', 'filter_curricmap', $parent->title);
        while ($ancestor && empty($ancestor->deleted)) {
            $url = $this->mapped_location_url($ancestor, $courseid);
            if ($url) {
                $label = get_string('partof', 'filter_curricmap', $ancestor->title);
                break;
            }
            $ancestor = curriculum::parent($ancestor->uuid);
        }
        if (!$url && $courseid !== null) {
            $url = new \moodle_url('/course/view.php', ['id' => $courseid]);
        }
        $icon = $OUTPUT->pix_icon('icon', $label, 'filter_curricmap');
        if ($url) {
            return \html_writer::link($url, $icon, ['class' => 'curricmap-uplink', 'title' => $label]);
        }
        return \html_writer::span($icon . ' ' . s($parent->title), 'curricmap-uplink text-muted');
    }

    /**
     * The Moodle location a node is mapped to in this course, deepest grain
     * first: book chapter, then activity, then section, then the course
     * itself (a course-grain binding - the central anchor - resolves to the
     * course start). Hidden activities are skipped, matching what the
     * viewing user can actually reach.
     *
     * @param \stdClass $node Node record.
     * @param int|null $courseid Viewing course id.
     * @return \moodle_url|null Null when the node is not mapped in this course.
     */
    protected function mapped_location_url(\stdClass $node, ?int $courseid): ?\moodle_url {
        global $DB;
        if ($courseid === null) {
            return null;
        }
        $rows = $DB->get_records('local_curricmap_binding', [
            'courseid' => $courseid, 'nodeuuid' => $node->uuid, 'status' => 'active',
        ], 'sortorder ASC, id ASC');
        if (!$rows) {
            return null;
        }
        $modinfo = get_fast_modinfo($courseid);
        $best = null;
        $bestgrain = -1;
        foreach ($rows as $row) {
            $url = null;
            $grain = 0;
            if (!empty($row->cmid)) {
                $cm = $modinfo->cms[(int) $row->cmid] ?? null;
                if (!$cm || !$cm->uservisible) {
                    continue;
                }
                if (!empty($row->subitemid) && $row->component === 'mod_book') {
                    $chapterparams = ['id' => $cm->id, 'chapterid' => (int) $row->subitemid];
                    $url = new \moodle_url('/mod/book/view.php', $chapterparams);
                    $grain = 3;
                } else if (!empty($row->subitemid)) {
                    continue;
                } else if ($cm->url) {
                    $url = $cm->url;
                    $grain = 2;
                } else {
                    $url = new \moodle_url('/course/section.php', ['id' => (int) $cm->section]);
                    $url->set_anchor('module-' . $cm->id);
                    $grain = 2;
                }
            } else if (!empty($row->sectionid)) {
                $url = new \moodle_url('/course/section.php', ['id' => (int) $row->sectionid]);
                $grain = 1;
            } else {
                $url = new \moodle_url('/course/view.php', ['id' => $courseid]);
            }
            if ($url && $grain > $bestgrain) {
                $best = $url;
                $bestgrain = $grain;
            }
        }
        return $best;
    }

    /**
     * The course's first visible curriculum map activity, if any.
     *
     * @return \moodle_url|null
     */
    protected function course_map_url(): ?\moodle_url {
        $courseid = $this->courseid();
        if ($courseid === null || !\core_component::get_component_directory('mod_curricmap')) {
            return null;
        }
        $modinfo = get_fast_modinfo($courseid);
        foreach ($modinfo->get_instances_of('curricmap') as $cm) {
            if ($cm->uservisible) {
                return $cm->url;
            }
        }
        return null;
    }
}
