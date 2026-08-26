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
use local_curricmap\api\resources;

/**
 * Tests for the curriculum placeholder filter against a seeded mini-mirror.
 *
 * @package   filter_curricmap
 * @copyright 2026 The Royal Veterinary College
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \filter_curricmap\text_filter
 */
final class text_filter_test extends \advanced_testcase {
    /** @var string The 2026/27 composed-key prefix. */
    const PREFIX = 'vet-med_2026_27';

    /** @var string The rolled-over (absent) composed-key prefix. */
    const OLDPREFIX = 'vet-med_2025_26';

    /** @var string Raw uuid of the year node. */
    const YEAR = 'aaaaaaaa-1111-4111-8111-111111111111';

    /** @var string Raw uuid of the strand node. */
    const STRAND = 'bbbbbbbb-2222-4222-8222-222222222222';

    /** @var string Raw uuid of the outcome node. */
    const OUTCOME = 'cccccccc-3333-4333-8333-333333333333';

    /**
     * Reset per test.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        text_filter::reset_caches();
    }

    /**
     * Seed a programme, a year > strand > outcome ladder, and an anchored course.
     *
     * @return \stdClass Ids and records: course, context, year/strand/outcome keys.
     */
    private function seed(): \stdClass {
        global $DB;

        $programme = (object) [
            'slug' => 'vet-med',
            'versionlabel' => '2026',
            'enabled' => 1,
            'lastsyncstatus' => 'success',
        ];
        $programme->id = $DB->insert_record('local_curricmap_programme', $programme);

        $out = new \stdClass();
        $out->yearkey = self::PREFIX . '_' . self::YEAR;
        $out->strandkey = self::PREFIX . '_' . self::STRAND;
        $out->outcomekey = self::PREFIX . '_' . self::OUTCOME;

        $yearid = $this->make_node($programme->id, null, 'year', 'Year 1', $out->yearkey);
        $strandid = $this->make_node($programme->id, $yearid, 'strand', 'Locomotor', $out->strandkey);
        $this->make_node($programme->id, $strandid, 'sessionoutcome', 'Describe the equine distal limb', $out->outcomekey);

        $out->course = $this->getDataGenerator()->create_course();
        $out->context = \context_course::instance($out->course->id);
        bindings::bind(['courseid' => $out->course->id], $out->yearkey, bindings::RELATION_ANCHOR, 'central');
        return $out;
    }

    /**
     * Insert one mirror node row, wiring parentid/path/depth.
     *
     * @param int $programmeid Programme id.
     * @param int|null $parentid Parent node id.
     * @param string $role Derived role.
     * @param string $title Title.
     * @param string $uuid Composed key.
     * @param int $deleted Soft-delete flag.
     * @return int Node id.
     */
    private function make_node(
        int $programmeid,
        ?int $parentid,
        string $role,
        string $title,
        string $uuid,
        int $deleted = 0
    ): int {
        global $DB;
        $parent = $parentid ? $DB->get_record('local_curricmap_node', ['id' => $parentid], '*', MUST_EXIST) : null;
        $record = (object) [
            'programmeid' => $programmeid,
            'uuid' => $uuid,
            'parentid' => $parentid,
            'depth' => $parent ? $parent->depth + 1 : 0,
            'role' => $role,
            'title' => $title,
            'sortorder' => 0,
            'source' => 'sofia',
            'deleted' => $deleted,
        ];
        $record->id = $DB->insert_record('local_curricmap_node', $record);
        $record->path = ($parent ? $parent->path : '/') . $record->id . '/';
        $DB->update_record('local_curricmap_node', $record);
        return (int) $record->id;
    }

    /**
     * A placeholder span as tiny_curricmap writes it.
     *
     * @param string $key Composed node key.
     * @param string $display inline, card or c4l.
     * @param string $extra Extra attributes.
     * @return string
     */
    private function placeholder(string $key, string $display = 'inline', string $extra = ''): string {
        return '<span class="curricmap" data-curricmap-node="' . $key . '"'
            . ' data-curricmap-display="' . $display . '"' . $extra . '>fallback text</span>';
    }

    /**
     * Run the filter over text in a context.
     *
     * @param string $text Text to filter.
     * @param \context $context Rendering context.
     * @return string
     */
    private function run_filter(string $text, \context $context): string {
        $filter = new text_filter($context, []);
        return $filter->filter($text, ['originalformat' => FORMAT_HTML]);
    }

    /**
     * Inline placeholders render the live title; Sofia links are staff-only.
     */
    public function test_inline_render_student_safe(): void {
        global $DB;
        $seed = $this->seed();
        $DB->set_field('local_curricmap_node', 'sofiaurl', 'https://sofia.example.com/n/1', ['uuid' => $seed->outcomekey]);

        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $seed->course->id, 'student');
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $seed->course->id, 'editingteacher');

        $this->setUser($student);
        $html = $this->run_filter('<p>Before ' . $this->placeholder($seed->outcomekey) . ' after</p>', $seed->context);
        $this->assertStringContainsString('Describe the equine distal limb', $html);
        $this->assertStringNotContainsString('fallback text', $html);
        $this->assertStringNotContainsString('sofia.example.com', $html);

        $this->setUser($teacher);
        $html = $this->run_filter($this->placeholder($seed->outcomekey), $seed->context);
        $this->assertStringContainsString('sofia.example.com', $html);
    }

    /**
     * Card mode renders a session's outcomes and only visible resources,
     * merging institutional and course-scoped rows.
     */
    public function test_card_resources_and_visibility(): void {
        $seed = $this->seed();
        $other = $this->getDataGenerator()->create_course();

        resources::add($seed->outcomekey, 'panopto', 'Gait lecture', 'https://example.com/p1');
        $mine = resources::add($seed->outcomekey, 'link', 'Course notes', 'https://example.com/n1', $seed->course->id);
        resources::add($seed->outcomekey, 'link', 'Elsewhere', 'https://example.com/x1', $other->id);
        $hidden = resources::add($seed->outcomekey, 'link', 'Hidden notes', 'https://example.com/h1', $seed->course->id);
        resources::set_visible($hidden, false);

        $html = $this->run_filter($this->placeholder($seed->outcomekey, 'card'), $seed->context);
        $this->assertStringContainsString('curricmap-card', $html);
        $this->assertStringContainsString('Gait lecture', $html);
        $this->assertStringContainsString('Course notes', $html);
        $this->assertStringNotContainsString('Hidden notes', $html);
        $this->assertStringNotContainsString('Elsewhere', $html);

        // A strand card lists its child outcomes.
        $html = $this->run_filter($this->placeholder($seed->strandkey, 'card'), $seed->context);
        $this->assertStringContainsString('Describe the equine distal limb', $html);
        $this->assertNotEmpty($mine);
    }

    /**
     * A stale year segment re-resolves under the course's anchor year.
     */
    public function test_anchor_year_fallback(): void {
        $seed = $this->seed();
        $stalekey = self::OLDPREFIX . '_' . self::OUTCOME;
        $html = $this->run_filter($this->placeholder($stalekey), $seed->context);
        $this->assertStringContainsString('Describe the equine distal limb', $html);
        $this->assertStringNotContainsString('no longer available', $html);
    }

    /**
     * A live node outside the anchored curriculum renders the honest notice.
     */
    public function test_not_in_course(): void {
        global $DB;
        $seed = $this->seed();
        $programmeid = (int) $DB->get_field('local_curricmap_programme', 'id', ['slug' => 'vet-med']);
        $foreignkey = 'vet-nur_2026_27_dddddddd-4444-4444-8444-444444444444';
        $this->make_node($programmeid, null, 'year', 'VN Year 1', $foreignkey);

        $html = $this->run_filter($this->placeholder($foreignkey), $seed->context);
        $this->assertStringContainsString('not part of this course', $html);
    }

    /**
     * Unknown keys degrade to the fallback text; deleted nodes keep their
     * last-known title. Neither breaks the page.
     */
    public function test_degradation(): void {
        global $DB;
        $seed = $this->seed();

        $html = $this->run_filter($this->placeholder(self::PREFIX . '_eeeeeeee-5555-4555-8555-555555555555'), $seed->context);
        $this->assertStringContainsString('fallback text', $html);
        $this->assertStringContainsString('no longer available', $html);

        $DB->set_field('local_curricmap_node', 'deleted', 1, ['uuid' => $seed->outcomekey]);
        $html = $this->run_filter($this->placeholder($seed->outcomekey), $seed->context);
        $this->assertStringContainsString('Describe the equine distal limb', $html);
        $this->assertStringContainsString('no longer available', $html);
    }

    /**
     * Quiz contexts and format_string calls leave placeholders untouched.
     */
    public function test_excluded_surfaces(): void {
        $seed = $this->seed();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $seed->course->id]);
        $quizcontext = \context_module::instance($quiz->cmid);

        $text = $this->placeholder($seed->outcomekey);
        $this->assertSame($text, $this->run_filter($text, $quizcontext));

        $filter = new text_filter($seed->context, []);
        $this->assertSame($text, $filter->filter($text, []));
    }

    /**
     * Adjacent c4l placeholders merge into ONE Components for Learning
     * block, one list item per outcome, in the c4l markup.
     */
    public function test_c4l_outcomes_block(): void {
        global $DB;
        $seed = $this->seed();
        $programmeid = (int) $DB->get_field('local_curricmap_programme', 'id', ['slug' => 'vet-med']);
        $strandid = (int) $DB->get_field('local_curricmap_node', 'id', ['uuid' => $seed->strandkey]);
        $secondkey = self::PREFIX . '_ffffffff-6666-4666-8666-666666666666';
        $this->make_node($programmeid, $strandid, 'sessionoutcome', 'Interpret equine gait', $secondkey);

        $text = '<p>' . $this->placeholder($seed->outcomekey, 'c4l') . ' '
            . $this->placeholder($secondkey, 'c4l') . '</p>';
        $html = $this->run_filter($text, $seed->context);
        $this->assertSame(1, substr_count($html, 'class="c4l-learningoutcomes"'));
        $this->assertStringContainsString('Learning Outcomes', $html);
        $this->assertStringContainsString(
            '<li><span style="font-size: 0.9375rem;">Describe the equine distal limb</span></li>',
            $html
        );
        $this->assertStringContainsString(
            '<li><span style="font-size: 0.9375rem;">Interpret equine gait</span></li>',
            $html
        );
        $this->assertStringNotContainsString('fallback text', $html);
    }

    /**
     * A container chip in c4l mode expands its child outcomes; a chip that
     * does not resolve keeps its notice beside the block.
     */
    public function test_c4l_container_and_degradation(): void {
        $seed = $this->seed();
        $html = $this->run_filter($this->placeholder($seed->strandkey, 'c4l'), $seed->context);
        $this->assertStringContainsString('c4l-learningoutcomes', $html);
        $this->assertStringContainsString('Describe the equine distal limb', $html);

        $text = $this->placeholder($seed->outcomekey, 'c4l') . ' '
            . $this->placeholder(self::PREFIX . '_eeeeeeee-5555-4555-8555-555555555555', 'c4l');
        $html = $this->run_filter($text, $seed->context);
        $this->assertSame(1, substr_count($html, 'class="c4l-learningoutcomes"'));
        $this->assertStringContainsString('no longer available', $html);
    }

    /**
     * The uplink option names the parent node.
     */
    public function test_uplink(): void {
        $seed = $this->seed();
        $html = $this->run_filter(
            $this->placeholder($seed->outcomekey, 'inline', ' data-curricmap-uplink="1"'),
            $seed->context
        );
        $this->assertStringContainsString('Part of: Locomotor', $html);
    }

    /**
     * A multi-key list block span as tiny_curricmap writes it (v0.7.0+).
     *
     * @param string[] $keys Composed node keys.
     * @param string $display card or c4l.
     * @param string $extra Extra attributes.
     * @return string
     */
    private function listblock(array $keys, string $display = 'c4l', string $extra = ''): string {
        return '<span class="curricmap" data-curricmap-nodes="' . implode(' ', $keys) . '"'
            . ' data-curricmap-display="' . $display . '"' . $extra . '>joined fallback</span>';
    }

    /**
     * A c4l list block renders ONE outcomes block from all its keys, in
     * curriculum order regardless of the order the keys were picked.
     */
    public function test_list_block_c4l_curriculum_order(): void {
        global $DB;
        $seed = $this->seed();
        $programmeid = (int) $DB->get_field('local_curricmap_programme', 'id', ['slug' => 'vet-med']);
        $strandid = (int) $DB->get_field('local_curricmap_node', 'id', ['uuid' => $seed->strandkey]);
        $secondkey = self::PREFIX . '_ffffffff-6666-4666-8666-666666666666';
        $secondid = $this->make_node($programmeid, $strandid, 'sessionoutcome', 'Interpret equine gait', $secondkey);
        // Curriculum order: gait BEFORE distal limb.
        $DB->set_field('local_curricmap_node', 'sortorder', 1, ['id' => $secondid]);
        $firstid = (int) $DB->get_field('local_curricmap_node', 'id', ['uuid' => $seed->outcomekey]);
        $DB->set_field('local_curricmap_node', 'sortorder', 2, ['id' => $firstid]);
        text_filter::reset_caches();

        // Keys deliberately in the WRONG (picked) order.
        $html = $this->run_filter($this->listblock([$seed->outcomekey, $secondkey]), $seed->context);
        $this->assertSame(1, substr_count($html, 'class="c4l-learningoutcomes"'));
        $this->assertStringContainsString('Describe the equine distal limb', $html);
        $this->assertStringContainsString('Interpret equine gait', $html);
        $gaitpos = strpos($html, 'Interpret equine gait');
        $limbpos = strpos($html, 'Describe the equine distal limb');
        $this->assertLessThan($limbpos, $gaitpos);
        $this->assertStringNotContainsString('joined fallback', $html);
    }

    /**
     * A card list block stacks one card per member; a container key in a c4l
     * block expands to its outcomes; a dead key degrades to a notice while
     * the rest of the block still renders.
     */
    public function test_list_block_cards_containers_and_degradation(): void {
        $seed = $this->seed();

        $html = $this->run_filter($this->listblock([$seed->strandkey, $seed->outcomekey], 'card'), $seed->context);
        $this->assertSame(2, substr_count($html, 'class="curricmap-card"'));

        $html = $this->run_filter($this->listblock([$seed->strandkey]), $seed->context);
        $this->assertStringContainsString('c4l-learningoutcomes', $html);
        $this->assertStringContainsString('Describe the equine distal limb', $html);

        $deadkey = self::PREFIX . '_eeeeeeee-5555-4555-8555-555555555555';
        $html = $this->run_filter($this->listblock([$seed->outcomekey, $deadkey]), $seed->context);
        $this->assertSame(1, substr_count($html, 'class="c4l-learningoutcomes"'));
        $this->assertStringContainsString('Describe the equine distal limb', $html);
        $this->assertStringContainsString('no longer available', $html);
    }
}
