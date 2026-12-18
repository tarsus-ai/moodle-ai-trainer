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

namespace mod_tarsuscoach\local\output;

#[\PHPUnit\Framework\Attributes\CoversClass(views::class)]
/**
 * The coach's page as Moodle sends it, before the coach's script runs.
 *
 * @package    mod_tarsuscoach
 * @category   test
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_tarsuscoach\local\output\views
 */
final class views_test extends \advanced_testcase {
    /**
     * Provider for test_send_comes_switched_off: a coach with one mode, and
     * one with every mode, the voice input and the teacher's tools.
     *
     * @return array
     */
    public static function coach_provider(): array {
        return [
            'ask only' => [['modes' => ['ask']]],
            'everything' => [[
                'modes' => ['ask', 'test', 'build', 'discuss'],
                'voice' => true,
                'teacher' => true,
                'demo' => true,
            ]],
        ];
    }

    /**
     * Send is the only submit button of the coach and comes switched off:
     * the coach's script switches it on once it handles it, so a click
     * before that cannot send the bare form and leave the page.
     *
     * @dataProvider coach_provider
     * @param array $config The client configuration.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('coach_provider')]
    public function test_send_comes_switched_off(array $config): void {
        global $PAGE;
        $this->resetAfterTest();
        $PAGE->set_context(\context_system::instance());

        $page = new \DOMDocument();
        $errors = libxml_use_internal_errors(true);
        $page->loadHTML('<?xml encoding="UTF-8"?>' . views::chat('tarsus-chat-1', $config));
        libxml_clear_errors();
        libxml_use_internal_errors($errors);

        $send = [];
        $others = [];
        foreach ($page->getElementsByTagName('button') as $button) {
            if (in_array('tarsus-chat-submit', explode(' ', $button->getAttribute('class')), true)) {
                $send[] = $button;
            } else {
                $others[] = $button->getAttribute('type');
            }
        }

        $this->assertCount(1, $send, 'one Send button');
        $this->assertSame('submit', $send[0]->getAttribute('type'));
        $this->assertTrue($send[0]->hasAttribute('disabled'), 'Send comes switched off');
        $this->assertNotSame([], $others);
        $this->assertSame(
            [],
            array_values(array_filter($others, static fn(string $type): bool => $type !== 'button')),
            'every other button is a plain button'
        );
    }
}
