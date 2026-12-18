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

namespace mod_tarsuscoach\local\service;

use mod_tarsuscoach\local\activity\didactics;
use mod_tarsuscoach\local\activity\settings;

#[\PHPUnit\Framework\Attributes\CoversClass(settings_api::class)]
/**
 * Adaptive language in the settings panel: a checkbox right after
 * accessible content, off until a teacher ticks it, and kept as it is
 * when the panel does not send it. Texts of the panel that carry a
 * value show the value.
 *
 * @package    mod_tarsuscoach
 * @category   test
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_tarsuscoach\local\service\settings_api
 */
final class settings_api_test extends \advanced_testcase {
    /**
     * The panel's fields by name, in their order.
     *
     * @param settings $settings The settings the panel shows.
     * @return array<string, array>
     */
    private function fields(settings $settings): array {
        $fields = [];
        foreach ((new settings_api($settings))->describe()['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                if (isset($field['name'])) {
                    $fields[$field['name']] = $field;
                }
            }
        }
        return $fields;
    }

    /**
     * The checkbox follows accessible content and shows the stored value.
     */
    public function test_the_checkbox(): void {
        $this->resetAfterTest();
        $settings = new settings();

        $fields = $this->fields($settings);
        $names = array_keys($fields);
        $this->assertSame('adaptivelanguage', $names[array_search('visualaccessibility', $names, true) + 1]);
        $this->assertSame('checkbox', $fields['adaptivelanguage']['type']);
        $this->assertSame(get_string('adaptivelanguage', 'mod_tarsuscoach'), $fields['adaptivelanguage']['label']);
        $this->assertSame(get_string('adaptivelanguage_help', 'mod_tarsuscoach'), $fields['adaptivelanguage']['help']);
        $this->assertFalse($fields['adaptivelanguage']['value'], 'off by default');

        $settings->adaptivelanguage = true;
        $this->assertTrue($this->fields($settings)['adaptivelanguage']['value']);
    }

    /**
     * Ticking and unticking change only this setting; a panel that does
     * not send it keeps the stored value.
     */
    public function test_apply(): void {
        $this->resetAfterTest();
        $plain = new settings();
        $this->assertSame([], (new settings_api($plain))->apply([]));
        $this->assertFalse($plain->adaptivelanguage, 'off unless ticked');

        $ticked = new settings();
        $api = new settings_api($ticked);
        $this->assertSame([], $api->apply(['adaptivelanguage' => 1]));
        $this->assertTrue($ticked->adaptivelanguage);
        $this->assertSame([], $api->apply([]));
        $this->assertTrue($ticked->adaptivelanguage, 'not sent: kept');
        $ticked->adaptivelanguage = false;
        $this->assertEquals($plain, $ticked, 'nothing else changed');

        $this->assertSame([], $api->apply(['adaptivelanguage' => 1, 'visualaccessibility' => 1]));
        $this->assertSame([], $api->apply(['adaptivelanguage' => 0]));
        $this->assertFalse($ticked->adaptivelanguage);
        $this->assertTrue($ticked->visualaccessibility, 'its neighbour stays as it is');
    }

    /**
     * The recommended learning pace and the three question-type headings
     * read as on the settings page; no text of the panel keeps a Moodle
     * placeholder such as {$a->label}.
     */
    public function test_texts_with_a_value(): void {
        $this->resetAfterTest();
        $fields = $this->fields(new settings());

        $recommended = 0;
        foreach ($fields['learntempo']['options'] as $option) {
            $value = (float) $option['value'];
            $label = didactics::tempo_label($value);
            if ($value === didactics::LEARN_TEMPO_DEFAULT) {
                $recommended++;
                $label = get_string('learntempo_recommended', 'mod_tarsuscoach', (object) ['label' => $label]);
            }
            $this->assertSame($label, $option['label']);
        }
        $this->assertSame(1, $recommended, 'one pace is the recommended one');

        foreach ([1 => 'difficulty_easy', 2 => 'difficulty_medium', 3 => 'difficulty_hard'] as $grade => $key) {
            $heading = get_string(
                'questiontypes_grade',
                'mod_tarsuscoach',
                (object) ['grade' => get_string($key, 'mod_tarsuscoach')]
            );
            $this->assertSame($heading, $fields['qtypes' . $grade]['label']);
        }

        $panel = (new settings_api(new settings()))->describe();
        $placeholders = [];
        array_walk_recursive($panel, function ($text) use (&$placeholders): void {
            if (is_string($text) && str_contains($text, '{$a')) {
                $placeholders[] = $text;
            }
        });
        $this->assertSame([], $placeholders, 'no text of the panel keeps a placeholder');
    }
}
