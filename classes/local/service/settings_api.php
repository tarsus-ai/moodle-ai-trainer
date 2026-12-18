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
use mod_tarsuscoach\local\activity\scoring;
use mod_tarsuscoach\local\activity\settings;
use mod_tarsuscoach\local\support\platform;
use mod_tarsuscoach\local\support\plan;

/**
 * The AI settings of one object for the teacher's settings panel, and the
 * one place where submitted settings are checked and applied - for the
 * panel and for the ILIAS settings tab alike.
 *
 * A setting outside the customer's package is shown, explained and locked;
 * a locked value posts nothing and the stored one is kept, so a package
 * upgrade later finds the teacher's choice intact.
 *
 * @package    mod_tarsuscoach
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class settings_api
{
    /** conversation styles, 1 closed .. 5 open. */
    private const STYLES = ['closed', 'lexical', 'tutorial', 'socratic', 'open'];

    /** Thinking levels with their language keys. */
    private const THINKING = [1 => 'fast', 2 => 'slow', 3 => 'deep', 4 => 'intense'];

    /** @var settings The activity's settings. */
    private settings $settings;

    /**
     * Keep the activity's settings to describe and change.
     *
     * @param settings $settings The activity's settings.
     */
    public function __construct(settings $settings) {
        $this->settings = $settings;
    }

    /**
     * A text of the plugin with its placeholders filled in (short for
     * platform::txt()).
     *
     * @param string $key The string identifier.
     * @param array $params Placeholder values by name.
     * @return string
     */
    private static function t(string $key, array $params = []): string {
        return platform::txt($key, $params);
    }

    /**
     * The settings panel: sections of fields with their values, options,
     * help texts and package locks.
     *
     * @return array<string, mixed>
     */
    public function describe(): array {
        $s = $this->settings;
        $planlock = static fn(string $key): string => self::t($key, ['plan' => plan::label()]);

        $modes = [];
        foreach (['ask', 'test', 'build', 'discuss'] as $mode) {
            $allowed = plan::allows_mode($mode);
            $modes[] = [
                'name' => $mode . 'enabled',
                'type' => 'checkbox',
                'label' => self::t('mode_' . $mode),
                'help' => self::t($mode . 'enabled_help'),
                'value' => $s->mode_enabled($mode),
                'locked' => !$allowed,
                'lockedtext' => $allowed ? '' : $planlock('plan_mode_unavailable'),
            ];
        }

        $levels = [];
        foreach (self::THINKING as $level => $key) {
            $levels[] = [
                'value' => (string) $level,
                'label' => self::t('thinking_' . $key),
                'help' => self::t('thinking_' . $key . '_help'),
            ];
        }
        $styles = [];
        foreach (self::STYLES as $i => $key) {
            $styles[] = ['value' => (string) ($i + 1), 'label' => self::t('style_' . $key)];
        }
        $dqr = [];
        foreach (didactics::DQR_LEVELS as $level) {
            $dqr[] = ['value' => (string) $level, 'label' => $level . ' – ' . self::t('dqr_level' . $level)];
        }
        $taxonomy = [];
        foreach ([1 => 'taxonomy_knowledge', 2 => 'taxonomy_understanding', 3 => 'taxonomy_application'] as $level => $key) {
            $taxonomy[] = ['value' => (string) $level, 'label' => self::t($key)];
        }
        $types = [];
        foreach (didactics::TYPES as $type) {
            $types[] = ['value' => $type, 'label' => self::t(didactics::type_label_key($type))];
        }
        $tempos = [];
        foreach (didactics::LEARN_TEMPOS as $value) {
            $label = didactics::tempo_label($value);
            $tempos[] = [
                'value' => (string) $value,
                'label' => $value === didactics::LEARN_TEMPO_DEFAULT
                    ? str_replace('{label}', $label, self::t('learntempo_recommended'))
                    : $label,
            ];
        }
        $methods = [];
        foreach (didactics::LEARNING_METHODS as $value) {
            $methods[] = ['value' => $value, 'label' => self::t('learningmethod_' . str_replace('-', '', $value))];
        }

        $aiallowed = plan::allows_ai_driven();
        $voiceallowed = plan::allows_voice_input();
        $grades = [];
        foreach ([1 => 'difficulty_easy', 2 => 'difficulty_medium', 3 => 'difficulty_hard'] as $grade => $key) {
            $grades[] = [
                'name' => 'qtypes' . $grade,
                'type' => 'multi',
                'label' => str_replace('{grade}', self::t($key), self::t('questiontypes_grade')),
                'help' => $grade === 1 ? self::t('questiontypes_help') : '',
                'options' => $types,
                'value' => array_values($s->questiontypes[$grade] ?? []),
            ];
        }

        return [
            'sections' => [
                ['title' => self::t('settings_modes'), 'fields' => $modes],
                ['title' => self::t('settings_interaction'), 'help' => self::t('settings_interaction_desc'), 'fields' => [
                    [
                        'name' => 'interactiontype', 'type' => 'radio', 'label' => self::t('interactiontype'),
                        'options' => [
                            [
                                'value' => plan::INTERACTION_TRAINER,
                                'label' => self::t('interaction_trainer'),
                                'help' => self::t('interaction_trainer_help'),
                            ],
                            [
                                'value' => plan::INTERACTION_AI,
                                'label' => self::t('interaction_ai'),
                                'help' => self::t('interaction_ai_help'),
                                'locked' => !$aiallowed,
                                'lockedtext' => $aiallowed ? '' : $planlock('plan_interaction_unavailable'),
                            ],
                        ],
                        'value' => $s->interactiontype,
                    ],
                    [
                        'name' => 'voiceinput',
                        'type' => 'checkbox',
                        'label' => self::t('voiceinput'),
                        'help' => self::t('voiceinput_help'),
                        'value' => $s->voiceinput,
                        'locked' => !$voiceallowed,
                        'lockedtext' => $voiceallowed ? '' : $planlock('plan_feature_locked'),
                    ],
                    [
                        'name' => 'referencesenabled',
                        'type' => 'checkbox',
                        'label' => self::t('referencesenabled'),
                        'help' => self::t('referencesenabled_help'),
                        'value' => $s->referencesenabled,
                    ],
                    [
                        'name' => 'visualaccessibility',
                        'type' => 'checkbox',
                        'label' => self::t('visualaccessibility'),
                        'help' => self::t('visualaccessibility_help'),
                        'value' => $s->visualaccessibility,
                    ],
                    [
                        'name' => 'adaptivelanguage',
                        'type' => 'checkbox',
                        'label' => self::t('adaptivelanguage'),
                        'help' => self::t('adaptivelanguage_help'),
                        'value' => $s->adaptivelanguage,
                    ],
                ]],
                ['title' => self::t('thinkinglevel'), 'help' => self::t('thinkinglevel_help'), 'fields' => [
                    [
                        'name' => 'thinkinglevel',
                        'type' => 'cards',
                        'label' => self::t('thinkinglevel'),
                        'options' => $levels,
                        'value' => (string) $s->thinkinglevel,
                    ],
                ]],
                ['title' => self::t('settings_general'), 'fields' => [
                    [
                        'name' => 'dqr',
                        'type' => 'select',
                        'label' => self::t('dqr'),
                        'help' => self::t('dqr_help'),
                        'options' => $dqr,
                        'value' => (string) $s->dqr,
                    ],
                    [
                        'name' => 'industry',
                        'type' => 'text',
                        'label' => self::t('industry'),
                        'help' => self::t('industry_help'),
                        'value' => $s->industry,
                        'maxlength' => 255,
                    ],
                    [
                        'name' => 'anticheat',
                        'type' => 'checkbox',
                        'label' => self::t('anticheat'),
                        'help' => self::t('anticheat_help'),
                        'value' => $s->anticheat,
                    ],
                ]],
                ['title' => self::t('settings_ask'), 'fields' => [
                    [
                        'name' => 'conversationstyle',
                        'type' => 'select',
                        'label' => self::t('conversationstyle'),
                        'help' => self::t('conversationstyle_help'),
                        'options' => $styles,
                        'value' => (string) $s->conversationstyle,
                    ],
                ]],
                ['title' => self::t('settings_test'), 'fields' => array_merge([
                    [
                        'name' => 'taxonomylevels',
                        'type' => 'multi',
                        'label' => self::t('taxonomylevels'),
                        'help' => self::t('taxonomylevels_help'),
                        'options' => $taxonomy,
                        'value' => array_map('strval', $s->taxonomylevels),
                    ],
                ], $grades, [
                    [
                        'name' => 'operators',
                        'type' => 'radio',
                        'label' => self::t('operators'),
                        'help' => self::t('operators_help'),
                        'options' => [
                            ['value' => didactics::OPERATORS_STANDARD, 'label' => self::t('operators_standard')],
                            ['value' => didactics::OPERATORS_IHK, 'label' => self::t('operators_ihk')],
                        ],
                        'value' => $s->operators,
                    ],
                    [
                        'name' => 'learntempo',
                        'type' => 'select',
                        'label' => self::t('learntempo'),
                        'help' => self::t('learntempo_help'),
                        'options' => $tempos,
                        'value' => (string) $s->learntempo,
                    ],
                ])],
                ['title' => self::t('settings_build'), 'fields' => [
                    [
                        'name' => 'learningmethod',
                        'type' => 'select',
                        'label' => self::t('learningmethod'),
                        'help' => self::t('learningmethod_help'),
                        'options' => $methods,
                        'value' => $s->learningmethod,
                    ],
                    [
                        'name' => 'gifenabled',
                        'type' => 'checkbox',
                        'label' => self::t('gifenabled'),
                        'help' => self::t('gifenabled_help'),
                        'value' => $s->gifenabled,
                    ],
                ]],
                ['title' => self::t('settings_lp'), 'fields' => [
                    [
                        'name' => 'completionprogress',
                        'type' => 'number',
                        'label' => self::t('completionprogress'),
                        'help' => self::t('completionprogress_help'),
                        'value' => (string) $s->completionprogress,
                        'min' => 0,
                        'max' => 100,
                        'suffix' => '%',
                    ],
                ]],
            ],
        ];
    }

    /**
     * Check submitted values and apply them to the settings. Values not
     * submitted keep their stored value; locked ones always do.
     *
     * @param array $values
     * @return array<string, string> Field name => error message; empty when applied.
     */
    public function apply(array $values): array {
        $s = $this->settings;
        $errors = [];
        $bool = static fn(string $name, bool $current): bool => array_key_exists($name, $values)
            ? !empty($values[$name])
            : $current;

        $wanted = [];
        $anymode = false;
        foreach (['ask', 'test', 'build', 'discuss'] as $mode) {
            $wanted[$mode] = plan::allows_mode($mode) ? $bool($mode . 'enabled', $s->mode_enabled($mode)) : $s->mode_enabled($mode);
            if ($wanted[$mode] && plan::allows_mode($mode)) {
                $anymode = true;
            }
        }
        if (!$anymode) {
            $errors['askenabled'] = self::t('error_modesrequired');
        }

        $taxonomy = array_key_exists('taxonomylevels', $values)
            ? didactics::encode_taxonomy_levels((array) $values['taxonomylevels'])
            : didactics::encode_taxonomy_levels($s->taxonomylevels);
        if ($taxonomy === '') {
            $errors['taxonomylevels'] = self::t('error_taxonomyrequired');
        }
        $map = [];
        foreach (didactics::GRADES as $grade) {
            $map[$grade] = array_key_exists('qtypes' . $grade, $values)
                ? array_values(array_intersect(array_map('strval', (array) $values['qtypes' . $grade]), didactics::TYPES))
                : array_values($s->questiontypes[$grade] ?? []);
            if ($map[$grade] === []) {
                $errors['qtypes' . $grade] = self::t('error_questiontypesrequired');
            }
        }
        $completion = array_key_exists('completionprogress', $values) ? $values['completionprogress'] : $s->completionprogress;
        if (!is_numeric($completion) || (int) $completion < 0 || (int) $completion > 100) {
            $errors['completionprogress'] = self::t('error_completion');
        }
        if ($errors !== []) {
            return $errors;
        }

        $s->askenabled = $wanted['ask'];
        $s->testenabled = $wanted['test'];
        $s->buildenabled = $wanted['build'];
        $s->discussenabled = $wanted['discuss'];
        if (array_key_exists('interactiontype', $values)) {
            $interaction = settings::interaction((string) $values['interactiontype']);
            // Agent mode outside the package keeps the stored choice.
            if (!($interaction === plan::INTERACTION_AI && !plan::allows_ai_driven())) {
                $s->interactiontype = $interaction;
            }
        }
        if (plan::allows_voice_input()) {
            $s->voiceinput = $bool('voiceinput', $s->voiceinput);
        }
        $s->referencesenabled = $bool('referencesenabled', $s->referencesenabled);
        $s->visualaccessibility = $bool('visualaccessibility', $s->visualaccessibility);
        $s->adaptivelanguage = $bool('adaptivelanguage', $s->adaptivelanguage);
        if (
            array_key_exists('thinkinglevel', $values)
            && in_array((int) $values['thinkinglevel'], settings::THINKING_LEVELS, true)
        ) {
            $s->thinkinglevel = (int) $values['thinkinglevel'];
        }
        if (array_key_exists('dqr', $values) && in_array((int) $values['dqr'], didactics::DQR_LEVELS, true)) {
            $s->dqr = (int) $values['dqr'];
        }
        if (array_key_exists('industry', $values)) {
            $s->industry = mb_substr(trim((string) $values['industry']), 0, 255);
        }
        $s->anticheat = $bool('anticheat', $s->anticheat);
        if (
            array_key_exists('conversationstyle', $values)
            && in_array((int) $values['conversationstyle'], didactics::STYLES, true)
        ) {
            $s->conversationstyle = (int) $values['conversationstyle'];
        }
        $s->taxonomylevels = didactics::decode_taxonomy_levels($taxonomy);
        $s->questiontypes = $map;
        if (array_key_exists('operators', $values)) {
            $s->operators = didactics::operators((string) $values['operators']);
        }
        if (array_key_exists('learntempo', $values)) {
            $s->learntempo = didactics::learn_tempo($values['learntempo']);
        }
        if (array_key_exists('learningmethod', $values)) {
            $s->learningmethod = didactics::learning_method((string) $values['learningmethod']);
        }
        $s->gifenabled = $bool('gifenabled', $s->gifenabled);
        $s->completionprogress = max(0, min(100, (int) $completion));
        return [];
    }

    /**
     * Apply and store the values sent from the settings panel.
     *
     * @param array $values
     * @return array<string, mixed>
     */
    public function save(array $values): array {
        $errors = $this->apply($values);
        if ($errors !== []) {
            return ['status' => 'error', 'error' => self::t('form_invalid'), 'errors' => $errors];
        }
        $this->settings->save();
        // A changed threshold or mode changes every learner's status.
        scoring::push_all($this->settings->objid);
        return ['status' => 'success', 'error' => '', 'message' => self::t('settings_saved')];
    }
}
