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

namespace mod_tarsuscoach\local\activity;

#[\PHPUnit\Framework\Attributes\CoversClass(conversation::class)]
/**
 * The language sent to the brain: the learner's own when the brain knows
 * it, English for any other.
 *
 * @package    mod_tarsuscoach
 * @category   test
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_tarsuscoach\local\activity\conversation
 */
final class conversation_test extends \advanced_testcase {
    /**
     * Moodle languages and what the brain is told.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function language_provider(): array {
        return [
            'English' => ['en', 'en'],
            'German' => ['de', 'de'],
            'German, informal' => ['de_du', 'de'],
            'French' => ['fr', 'fr'],
            'Chinese, simplified' => ['zh_cn', 'zh'],
            'Portuguese (Brazil), unknown to the brain' => ['pt_br', 'en'],
            'Polish, unknown to the brain' => ['pl', 'en'],
        ];
    }

    /**
     * The learner's language when the brain supports it, else English.
     *
     * @dataProvider language_provider
     * @param string $moodle The learner's language in Moodle.
     * @param string $expected What the brain is told.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('language_provider')]
    public function test_language(string $moodle, string $expected): void {
        global $SESSION;
        $this->resetAfterTest();
        $previous = $SESSION->forcelang ?? null;
        $SESSION->forcelang = $moodle;
        try {
            $this->assertSame($expected, conversation::language());
        } finally {
            if ($previous === null) {
                unset($SESSION->forcelang);
            } else {
                $SESSION->forcelang = $previous;
            }
        }
    }
}
