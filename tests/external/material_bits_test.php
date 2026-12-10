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

namespace mod_tarsuscoach\external;

use core_external\external_api;
use mod_tarsuscoach\local\client\client_factory;
use mod_tarsuscoach\local\client\mock_client;
use mod_tarsuscoach\local\client\transport_exception;
use mod_tarsuscoach\local\index\status;
use mod_tarsuscoach\local\material\resource_id;
use mod_tarsuscoach\local\service\manager_api;

#[\PHPUnit\Framework\Attributes\CoversClass(get_material_bits::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(edit_material_bit::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(delete_material_bit::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(manager_api::class)]
/**
 * The knowledge blocks on the materials page, called the way the page
 * calls them (demo mode answers instead of Tarsus): who may call them,
 * which blocks they reach and what they answer.
 *
 * @package    mod_tarsuscoach
 * @category   test
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_tarsuscoach\external\get_material_bits
 * @covers     \mod_tarsuscoach\external\edit_material_bit
 * @covers     \mod_tarsuscoach\external\delete_material_bit
 * @covers     \mod_tarsuscoach\local\service\manager_api
 */
final class material_bits_test extends \advanced_testcase {
    /** What Tarsus answers when a resource's last block is to be deleted. */
    private const LAST_BLOCK = 'AT LEAST ONE BIT IS REQUIRED. TO DELETE ALL BITS UNTRACK THE ENTIRE RESOURCE';

    /** What Tarsus answers for a block it no longer holds. */
    private const NO_BLOCK = 'BIT ID IS UNAVAILABLE OR NO LONGER AVAILABLE';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity. */
    private \stdClass $tarsus;

    /** @var \stdClass A learner of the course. */
    private \stdClass $learner;

    /** @var \stdClass A teacher of the course. */
    private \stdClass $teacher;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->tarsus = $generator->create_module('tarsuscoach', ['course' => $this->course->id]);
        $this->learner = $generator->create_and_enrol($this->course, 'student');
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    #[\Override]
    protected function tearDown(): void {
        client_factory::override(null);
        parent::tearDown();
    }

    /**
     * Call an external function as the page does; the coach's reply.
     *
     * @param string $name The function, without the plugin's prefix.
     * @param array $args Its parameters besides the course module.
     * @return array The reply, decoded.
     */
    private function call(string $name, array $args = []): array {
        // The page sends the session key with every request.
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function('mod_tarsuscoach_' . $name, ['cmid' => $this->tarsus->cmid] + $args);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return json_decode($result['data']['json'], true);
    }

    /**
     * The error of a call that must fail.
     *
     * @param string $name The function, without the plugin's prefix.
     * @param array $args Its parameters besides the course module.
     * @return string The exception's error code.
     */
    private function refused(string $name, array $args = []): string {
        // The page sends the session key with every request.
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function('mod_tarsuscoach_' . $name, ['cmid' => $this->tarsus->cmid] + $args);
        $this->assertTrue($result['error']);
        return (string) $result['exception']->errorcode;
    }

    /**
     * A page of a course with its status in the brain.
     *
     * @param string $status The status, or '' for material the brain never saw.
     * @param \stdClass|null $course The course; null for the activity's course.
     * @return string The page's resource id.
     */
    private function material(string $status, ?\stdClass $course = null): string {
        global $DB;
        $course = $course ?? $this->course;
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $resourceid = resource_id::build((int) $course->id, 'page', (int) $page->cmid);
        if ($status !== '') {
            $DB->insert_record('tarsuscoach_material', [
                'resourceid' => $resourceid,
                'assetid' => resource_id::asset_id((int) $course->id),
                'courseid' => $course->id,
                'sourcetype' => 'page',
                'sourceid' => $page->cmid,
                'status' => $status,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }
        return $resourceid;
    }

    /**
     * The ids of the blocks of a resource, as the panel gets them.
     *
     * @param string $resourceid The resource.
     * @return string[]
     */
    private function block_ids(string $resourceid): array {
        $reply = $this->call('get_material_bits', ['resourceid' => $resourceid]);
        $this->assertTrue($reply['ok'], json_encode($reply));
        return array_column($reply['bits'], 'id');
    }

    /**
     * The parameters of a change to a block.
     *
     * @param string $resourceid The resource.
     * @param string $bitid The block.
     * @param string $title Its new title.
     * @param string $text Its new text.
     * @return array
     */
    private static function change(string $resourceid, string $bitid, string $title, string $text): array {
        return ['resourceid' => $resourceid, 'bitid' => $bitid, 'title' => $title, 'text' => $text];
    }

    /**
     * Demo mode, except that changing or deleting a block fails the way
     * Tarsus refuses it.
     *
     * @param string $answer What Tarsus answers.
     */
    private function tarsus_refuses(string $answer): void {
        client_factory::override(new class ($answer) extends mock_client {
            /** @var string What Tarsus answers. */
            private string $answer;

            /**
             * Remember the answer.
             *
             * @param string $answer What Tarsus answers.
             */
            public function __construct(string $answer) {
                parent::__construct();
                $this->answer = $answer;
            }

            #[\Override]
            public function edit_bit(string $bitid, string $title, string $text): array {
                throw new transport_exception(400, 'refused', $this->answer);
            }

            #[\Override]
            public function delete_bit(string $bitid, string $resourceid): bool {
                throw new transport_exception(400, 'refused', $this->answer);
            }
        });
    }

    /**
     * Only teachers reach the blocks.
     */
    public function test_learners_are_refused(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->learner);
        $this->assertSame('nopermissions', $this->refused('get_material_bits', ['resourceid' => $resourceid]));
        $this->assertSame('nopermissions', $this->refused('edit_material_bit', self::change($resourceid, 'any', '', 'Changed')));
        $this->assertSame('nopermissions', $this->refused('delete_material_bit', ['resourceid' => $resourceid, 'bitid' => 'any']));
    }

    /**
     * The blocks of indexed material, without the resource they belong to.
     */
    public function test_blocks_of_indexed_material(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);

        $reply = $this->call('get_material_bits', ['resourceid' => $resourceid]);

        $this->assertTrue($reply['ok'], json_encode($reply));
        $this->assertSame('', $reply['error']);
        $this->assertSame('', $reply['offset']);
        $this->assertFalse($reply['changed']);
        $this->assertCount(3, $reply['bits']);
        $this->assertSame(['id', 'type', 'title', 'text', 'image', 'edited'], array_keys($reply['bits'][0]));
        $this->assertSame('Sample block 1', $reply['bits'][0]['title']);
        $this->assertFalse($reply['bits'][0]['edited']);
    }

    /**
     * Material that changed in the course is about to be indexed again:
     * the panel says so.
     */
    public function test_changed_material(): void {
        $resourceid = $this->material(status::PENDING_REINDEX);
        $this->setUser($this->teacher);

        $reply = $this->call('get_material_bits', ['resourceid' => $resourceid]);

        $this->assertTrue($reply['ok'], json_encode($reply));
        $this->assertTrue($reply['changed']);
    }

    /**
     * Material the brain does not hold has no blocks; the row is sent
     * along, so the list shows its status.
     */
    public function test_material_not_indexed(): void {
        $this->setUser($this->teacher);
        foreach ([$this->material(status::NOT_INDEXED), $this->material('')] as $resourceid) {
            $reply = $this->call('get_material_bits', ['resourceid' => $resourceid]);
            $this->assertFalse($reply['ok']);
            $this->assertSame(get_string('bits_not_indexed', 'mod_tarsuscoach'), $reply['error']);
            $this->assertFalse($reply['row']['canbits']);
        }
    }

    /**
     * Material of another course is neither shown nor changed from here.
     */
    public function test_material_of_another_course(): void {
        $other = $this->getDataGenerator()->create_course();
        $resourceid = $this->material(status::INDEXED, $other);
        $this->setUser($this->teacher);
        $refusal = get_string('invalid_resource', 'mod_tarsuscoach');

        $this->assertSame($refusal, $this->call('get_material_bits', ['resourceid' => $resourceid])['error']);
        $this->assertSame($refusal, $this->call('edit_material_bit', self::change($resourceid, 'any', '', 'Changed'))['error']);
        $this->assertSame($refusal, $this->call('delete_material_bit', ['resourceid' => $resourceid, 'bitid' => 'any'])['error']);
    }

    /**
     * A changed block comes back under a new id, marked as changed.
     */
    public function test_edit_block(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        $bitid = $this->block_ids($resourceid)[0];

        $reply = $this->call('edit_material_bit', self::change($resourceid, $bitid, ' New title ', ' New text '));

        $this->assertTrue($reply['ok'], json_encode($reply));
        $this->assertNotSame($bitid, $reply['bit']['id']);
        $this->assertSame('New title', $reply['bit']['title']);
        $this->assertSame('New text', $reply['bit']['text']);
        $this->assertTrue($reply['bit']['edited']);
        $this->assertArrayNotHasKey('sourceid', $reply['bit']);
    }

    /**
     * A block needs a text, and title and text have a limit.
     */
    public function test_edit_checks_the_text(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        $bitid = $this->block_ids($resourceid)[0];
        $edit = function (string $title, string $text) use ($resourceid, $bitid): array {
            return $this->call('edit_material_bit', self::change($resourceid, $bitid, $title, $text));
        };

        $this->assertSame(get_string('bit_text_required', 'mod_tarsuscoach'), $edit('Title', " \n ")['error']);
        $toolong = get_string('bit_too_long', 'mod_tarsuscoach');
        $this->assertSame($toolong, $edit(str_repeat('a', 1001), 'Text')['error']);
        $this->assertSame($toolong, $edit('Title', str_repeat('a', 50001))['error']);
        $this->assertTrue($edit(str_repeat('ä', 1000), str_repeat('ä', 50000))['ok']);
    }

    /**
     * A block of other material, or one the brain does not know, is not
     * changed: the panel loads the list anew.
     */
    public function test_foreign_or_unknown_block(): void {
        $resourceid = $this->material(status::INDEXED);
        $otherid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        $foreign = $this->block_ids($otherid)[0];
        $gone = get_string('bit_gone', 'mod_tarsuscoach');

        foreach ([$foreign, 'not-a-block', ''] as $bitid) {
            $edited = $this->call('edit_material_bit', self::change($resourceid, $bitid, '', 'Changed'));
            $this->assertTrue($edited['gone'] ?? false, json_encode($edited));
            $this->assertSame($gone, $edited['error']);

            $deleted = $this->call('delete_material_bit', ['resourceid' => $resourceid, 'bitid' => $bitid]);
            $this->assertTrue($deleted['gone'] ?? false, json_encode($deleted));
        }
    }

    /**
     * A block is deleted.
     */
    public function test_delete_block(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        $bitid = $this->block_ids($resourceid)[1];

        $reply = $this->call('delete_material_bit', ['resourceid' => $resourceid, 'bitid' => $bitid]);

        $this->assertSame(['ok' => true, 'error' => ''], $reply);
    }

    /**
     * The brain keeps a resource's last block, and the panel says so.
     */
    public function test_last_block_stays(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        $bitid = $this->block_ids($resourceid)[0];
        $this->tarsus_refuses(self::LAST_BLOCK);

        $reply = $this->call('delete_material_bit', ['resourceid' => $resourceid, 'bitid' => $bitid]);

        $this->assertFalse($reply['ok']);
        $this->assertTrue($reply['last']);
        $this->assertSame(get_string('bit_last', 'mod_tarsuscoach'), $reply['error']);
    }

    /**
     * A block the brain dropped in the meantime (the material was indexed
     * again) is reported as gone.
     */
    public function test_block_dropped_by_the_brain(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        $bitid = $this->block_ids($resourceid)[0];
        $this->tarsus_refuses(self::NO_BLOCK);

        $edited = $this->call('edit_material_bit', self::change($resourceid, $bitid, '', 'New'));
        $deleted = $this->call('delete_material_bit', ['resourceid' => $resourceid, 'bitid' => $bitid]);

        $this->assertTrue($edited['gone']);
        $this->assertTrue($deleted['gone']);
    }

    /**
     * Any other refusal of Tarsus is an error the panel shows; the page
     * keeps working.
     */
    public function test_other_refusal(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        $bitid = $this->block_ids($resourceid)[0];
        $this->tarsus_refuses('SOMETHING ELSE');
        $this->expectOutputRegex('/transport error/');

        $reply = $this->call('delete_material_bit', ['resourceid' => $resourceid, 'bitid' => $bitid]);

        $this->assertFalse($reply['ok']);
        $this->assertArrayNotHasKey('gone', $reply);
        $this->assertSame(get_string('transport_error', 'mod_tarsuscoach'), $reply['error']);
    }

    /**
     * When Tarsus cannot be reached, the panel says so.
     */
    public function test_unreachable_brain(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        client_factory::override(new mock_client(true, 503));
        $this->expectOutputRegex('/transport error/');

        $reply = $this->call('get_material_bits', ['resourceid' => $resourceid]);

        $this->assertFalse($reply['ok']);
        $this->assertSame(get_string('transport_error', 'mod_tarsuscoach'), $reply['error']);
    }

    /**
     * A deletion Tarsus does not confirm is reported as failed.
     */
    public function test_delete_not_confirmed(): void {
        $resourceid = $this->material(status::INDEXED);
        $this->setUser($this->teacher);
        $bitid = $this->block_ids($resourceid)[0];
        client_factory::override(new class extends mock_client {
            #[\Override]
            public function delete_bit(string $bitid, string $resourceid): bool {
                return false;
            }
        });

        $reply = $this->call('delete_material_bit', ['resourceid' => $resourceid, 'bitid' => $bitid]);

        $this->assertSame(['ok' => false, 'error' => get_string('action_failed', 'mod_tarsuscoach')], $reply);
    }
}
