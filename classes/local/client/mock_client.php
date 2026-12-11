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

namespace mod_tarsuscoach\local\client;

use mod_tarsuscoach\local\activity\didactics;
use mod_tarsuscoach\local\support\config;

/**
 * Deterministic, stateful mock Tarsus client.
 *
 * Serves every call in mock mode, so the whole plugin - indexation state
 * machine, guardrails and the three learner modes - can be tried out
 * without an API key, network traffic or credits. Unlike a fixture-only
 * mock it remembers each learner's conversation per activity (in the
 * plugin's own settings table), so reloading the page reopens the history,
 * answers earn experience points, units add up to completion and the
 * learning progress moves, exactly as with the real brain.
 *
 * @package    mod_tarsuscoach
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mock_client implements client_interface
{
    /** Experience points the practice mode offers in total. */
    private const XP_TOTAL = 12.0;

    /** Learning units the build mode offers in total. */
    private const UNITS_TOTAL = 9.0;

    /** Learning stacks until the course is complete. */
    private const STACKS = 3;

    /** A small JPEG picture (as source pictures come: data:image/jpg). */
    private const JPEG = '/9j/4AAQSkZJRgABAQAAAAAAAAD/2wBDAAoHBwgHBgoICAgLCgoLDhgQDg0NDh0VFhEYIx8lJCIfIiEmKzcvJik0KSEiMEExNDk7'
        . 'Pj4+JS5ESUM8SDc9Pjv/2wBDAQoLCw4NDhwQEBw7KCIoOzs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7'
        . 'Ozs7Ozs7Ozv/wAARCAAgADADASIAAhEBAxEB/8QAFgABAQEAAAAAAAAAAAAAAAAAAAQF/8QAFhABAQEAAAAAAAAAAAAAAAAAABNh'
        . '/8QAFwEBAQEBAAAAAAAAAAAAAAAAAAUDBP/EABYRAQEBAAAAAAAAAAAAAAAAAAARFP/aAAwDAQACEQMRAD8A1qlUVSrkzpNW1Koq'
        . 'lTOVbUqiqVM5UVSqKuldX87GralUVdK6ZyralUVdK6Zyv//Z';

    /** @var bool When true, track returns 'pending-confirmation'; otherwise 'indexed'. */
    protected bool $async;

    /** @var int When non-zero, every call throws a transport_exception with this HTTP status. */
    protected int $simulatestatus;

    /**
     * Set how tracking answers and whether every call fails.
     *
     * @param bool $async          When true, track returns 'pending-confirmation'
     *                             (asynchronous indexing); otherwise 'indexed'.
     * @param int  $simulatestatus When non-zero, every call throws a
     *                             transport_exception with this HTTP status.
     */
    public function __construct(bool $async = true, int $simulatestatus = 0) {
        $this->async = $async;
        $this->simulatestatus = $simulatestatus;
    }

    /**
     * Throw a transport_exception with the simulated HTTP status, if one is set.
     */
    protected function maybe_fail(): void {
        if ($this->simulatestatus !== 0) {
            throw new transport_exception($this->simulatestatus, 'mock simulated failure');
        }
    }

    // ------------------------------------------------------------------
    // Material.

    /**
     * Pretend to track a resource. Nothing is sent; the bit reference is
     * made from the resource id.
     *
     * @param array $resource Resource payload; only 'resource_id' is read.
     * @return array<string, mixed> 'status' per $async and a mock 'bitref'.
     */
    public function track_resource(array $resource): array {
        $this->maybe_fail();

        $resourceid = (string) ($resource['resource_id'] ?? 'mock-resource');

        return [
            'status' => $this->async ? 'pending-confirmation' : 'indexed',
            'bitref' => 'mock-bit-' . sha1($resourceid),
        ];
    }

    /**
     * Report every given resource as removed.
     *
     * @param string[] $resourceids Ids of the resources to remove.
     * @return array<string, string> Resource id => 'removed'.
     */
    public function untrack_resource(array $resourceids): array {
        $this->maybe_fail();

        $result = [];
        foreach ($resourceids as $resourceid) {
            $result[(string) $resourceid] = 'removed';
        }
        return $result;
    }

    /**
     * Report every given asset as removed.
     *
     * @param string[] $assetids Ids of the assets.
     * @return array<string, string> Asset id => 'removed'.
     */
    public function untrack_assets(array $assetids): array {
        $this->maybe_fail();

        $result = [];
        foreach ($assetids as $assetid) {
            $result[(string) $assetid] = 'removed';
        }
        return $result;
    }

    /**
     * Report the resource as indexed.
     *
     * @param string $resourceid Id of the resource.
     * @return array<string, mixed> 'status' indexed and a mock 'bitref'.
     */
    public function get_resource_status(string $resourceid): array {
        $this->maybe_fail();

        return [
            'status' => 'indexed',
            'bitref' => 'mock-bit-' . sha1($resourceid),
        ];
    }

    /**
     * Report every given resource as tracked and indexed.
     *
     * @param string[] $resourceids Ids of the resources.
     * @return array<string, array{status: string, tracked: bool, brainstatus: string}> Resource id => status.
     */
    public function check_tracked_resources(array $resourceids): array {
        $this->maybe_fail();

        $result = [];
        foreach (array_unique(array_map('strval', $resourceids)) as $resourceid) {
            $result[$resourceid] = [
                'status' => 'indexed',
                'tracked' => true,
                'brainstatus' => 'done',
            ];
        }
        return $result;
    }

    // ------------------------------------------------------------------
    // Knowledge blocks.

    /** Sample blocks of every resource. */
    private const SAMPLE_BITS = 3;

    /**
     * Three sample blocks of the resource, on one page.
     *
     * @param string $resourceid The resource.
     * @param string $offset Where the page starts (ignored: there is one page).
     * @param int $limit At most this many blocks.
     * @return array{bits: array<int, array<string, mixed>>, offset: string} The blocks; offset ''.
     */
    public function list_bits(string $resourceid, string $offset, int $limit): array {
        $this->maybe_fail();

        $bits = [];
        for ($number = 1; $number <= min(self::SAMPLE_BITS, max(1, $limit)); $number++) {
            $bits[] = self::sample_bit($resourceid, self::sample_bit_id($resourceid, (string) $number), $number);
        }
        return ['bits' => $bits, 'offset' => ''];
    }

    /**
     * The sample blocks with these ids. A sample block's id names its
     * resource, so it is found again in a later request.
     *
     * @param string[] $bitids Ids of the blocks.
     * @return array<int, array<string, mixed>> The blocks.
     */
    public function find_bits(array $bitids): array {
        $this->maybe_fail();

        $found = [];
        foreach (array_unique(array_map('strval', $bitids)) as $bitid) {
            $resourceid = self::sample_bit_source($bitid);
            if ($resourceid !== '') {
                $found[] = self::sample_bit($resourceid, $bitid, 1);
            }
        }
        return $found;
    }

    /**
     * A sample block with the new title and text, under a new id, marked
     * as changed by a person.
     *
     * @param string $bitid The block.
     * @param string $title Its new title.
     * @param string $text Its new text.
     * @return array<string, mixed> The block as it is now.
     */
    public function edit_bit(string $bitid, string $title, string $text): array {
        $this->maybe_fail();

        $resourceid = self::sample_bit_source($bitid);
        if ($resourceid === '') {
            throw new transport_exception(400, 'mock block unknown', 'BIT ID IS UNAVAILABLE OR NO LONGER AVAILABLE');
        }
        $newid = self::sample_bit_id($resourceid, 'e' . substr(sha1($bitid . "\n" . $title . "\n" . $text), 0, 12));
        return self::sample_bit($resourceid, $newid, 1, $title, $text);
    }

    /**
     * Confirm the deletion of a sample block of the resource.
     *
     * @param string $bitid The block.
     * @param string $resourceid The resource it belongs to.
     * @return bool True.
     */
    public function delete_bit(string $bitid, string $resourceid): bool {
        $this->maybe_fail();

        if (self::sample_bit_source($bitid) !== $resourceid) {
            throw new transport_exception(400, 'mock block unknown', 'BIT ID IS UNAVAILABLE OR NO LONGER AVAILABLE');
        }
        return true;
    }

    /**
     * The id of a sample block: it carries its resource.
     *
     * @param string $resourceid The resource.
     * @param string $suffix What tells the resource's blocks apart.
     * @return string
     */
    private static function sample_bit_id(string $resourceid, string $suffix): string {
        return 'mock-' . bin2hex($resourceid) . '-' . $suffix;
    }

    /**
     * The resource a sample block's id carries, or '' for any other id.
     *
     * @param string $bitid The block.
     * @return string
     */
    private static function sample_bit_source(string $bitid): string {
        $parts = explode('-', $bitid);
        if (count($parts) !== 3 || $parts[0] !== 'mock' || $parts[2] === '') {
            return '';
        }
        $hex = $parts[1];
        if ($hex === '' || strlen($hex) % 2 !== 0 || !ctype_xdigit($hex)) {
            return '';
        }
        return (string) hex2bin($hex);
    }

    /**
     * One sample block, as the HTTP client returns blocks.
     *
     * @param string $resourceid The resource.
     * @param string $bitid The block's id.
     * @param int $number Its place in the resource.
     * @param string|null $title Its title; null for the sample title.
     * @param string|null $text Its text; null for the sample text (a changed block has both).
     * @return array<string, mixed>
     */
    private static function sample_bit(
        string $resourceid,
        string $bitid,
        int $number,
        ?string $title = null,
        ?string $text = null
    ): array {
        return http_client::block_item([
            'id' => $bitid,
            'type' => 'text',
            'title' => $title ?? 'Sample block ' . $number,
            'text' => $text ?? 'Sample block ' . $number . ' of this material, as Tarsus makes it from the text.',
            'redacted' => $text !== null,
            'metadata' => ['sourceId' => $resourceid, 'bitPositionInSource' => $number],
        ]);
    }

    /**
     * Five sample voices: two German, two English and one French.
     *
     * @return array<int, array{alias: string, country: string, gender: string}> The voices.
     */
    public function list_voices(): array {
        $this->maybe_fail();

        return [
            ['alias' => 'Sara', 'country' => 'de-DE', 'gender' => 'female'],
            ['alias' => 'Philip', 'country' => 'de-DE', 'gender' => 'male'],
            ['alias' => 'Abigail', 'country' => 'en-US', 'gender' => 'female'],
            ['alias' => 'Daniel', 'country' => 'en-US', 'gender' => 'male'],
            ['alias' => 'Maria', 'country' => 'fr-FR', 'gender' => 'female'],
        ];
    }

    /**
     * Three sample brains: an active one, an inactive one and one whose id
     * marks it as deleted.
     *
     * @return array<int, array{brainid: string, active: bool, language: string, tag: string, timecreated: int}> The brains.
     */
    public function list_brains(): array {
        $this->maybe_fail();

        return [
            [
                'brainid' => 'mock-brain-default',
                'active' => true,
                'language' => 'de',
                'tag' => 'default',
                'timecreated' => 1726722755,
            ],
            [
                'brainid' => 'mock-brain-retired',
                'active' => false,
                'language' => 'en',
                'tag' => 'default',
                'timecreated' => 1700000000,
            ],
            [
                'brainid' => 'deleted-mock-brain-old',
                'active' => false,
                'language' => 'de',
                'tag' => 'default',
                'timecreated' => 1690000000,
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Conversation.

    /**
     * Answer with a simulated reply in the user's language; with ai-driven
     * interaction the answer is one of the bundled demo pages. The first
     * call of a conversation brings the welcome too, and everything goes
     * into the stored feed.
     *
     * @param array $params Conversation parameters incl. 'query' or 'audiofile', 'replytostack', 'replytowidget'.
     * @return array{answer: string, html: string, question: string, widgetid: string, sources: bool,
     *     messages: array<int, array{title: string, text: string}>, progress: array<string, float>}
     *     The answer with its question and widget id, the messages and the progress figures.
     */
    public function generate_widgets(array $params): array {
        $this->maybe_fail();
        $state = $this->load($params);

        $messages = [];
        if (empty($state['welcomed'])) {
            $state['welcomed'] = true;
            $welcome = [
                'title' => (string) ($params['contextname'] ?? ''),
                'text' => self::de($params)
                    ? "**Willkommen!** Ich bin " . (string) ($params['robotname'] ?? 'Tarsus')
                        . ". Stelle mir Fragen zu den Kursmaterialien, teste dein Wissen oder baue es Schritt für Schritt auf."
                        . "\n\n_(Demo-Modus: die Antworten sind simuliert.)_"
                    : "**Welcome!** I am " . (string) ($params['robotname'] ?? 'Tarsus')
                        . ". Ask me about the course material, test your knowledge or build it up step by step."
                        . "\n\n_(Demo mode: answers are simulated.)_",
            ];
            $messages[] = $welcome;
            $state['feed'][] = ['kind' => 'message', 'title' => $welcome['title'], 'text' => $welcome['text']];
        }

        $query = trim((string) ($params['query'] ?? ''));
        if ((string) ($params['audiofile'] ?? '') !== '') {
            // A spoken question: Tarsus would return the text of the recording.
            $query = self::de($params) ? 'Was ist der Unterschied zwischen Lichtreaktion und Calvin-Zyklus? (Demo-Aufnahme)'
                : 'What is the difference between the light reaction and the Calvin cycle? (demo recording)';
        }
        $scope = count((array) ($params['resourceids'] ?? []));
        $reply = trim((string) ($params['replytowidget'] ?? ($params['replytostack'] ?? '')));
        if (self::de($params)) {
            $answer = "Du hast gefragt: *" . $query . "*\n\n"
                . "Im Demo-Modus antworte ich mit einer simulierten Antwort. Mit dem echten Brain wäre sie in den "
                . "**" . $scope . "** einbezogenen Material(ien) verankert"
                . ($reply !== '' ? ", bezogen auf das gewählte Element" : '') . ".\n\n"
                . "| Einstellung | Wert |\n|---|---|\n"
                . "| Gesprächsstil | " . (int) ($params['conversationstyle'] ?? 3) . " |\n"
                . "| DQR-Niveau | " . (int) ($params['dqr'] ?? 6) . " |\n\n"
                . "Eine Formel zur Probe:\n\n$$\na^2 + b^2 = c^2\n$$";
        } else {
            $answer = "You asked: *" . $query . "*\n\n"
                . "In demo mode I reply with a simulated answer. With the real brain it would be grounded in the "
                . "**" . $scope . "** included material(s)"
                . ($reply !== '' ? ", focused on the element you picked" : '') . ".\n\n"
                . "| Setting | Value |\n|---|---|\n"
                . "| Conversation style | " . (int) ($params['conversationstyle'] ?? 3) . " |\n"
                . "| DQR level | " . (int) ($params['dqr'] ?? 6) . " |\n\n"
                . "A formula for good measure:\n\n$$\na^2 + b^2 = c^2\n$$";
        }
        $html = '';
        if (($params['interactiontype'] ?? '') === 'ai-driven') {
            // AI-driven interaction: the answer is an interactive page.
            $turn = (int) ($state['pageturn'] ?? 0);
            $state['pageturn'] = $turn + 1;
            $html = self::page(['speed', 'discharge', 'cylinder'][$turn % 3], self::de($params));
        }
        $widgetid = 'mock-a-' . substr(sha1(uniqid('', true)), 0, 10);
        $state['feed'][] = ['kind' => 'exchange', 'id' => $widgetid, 'state' => 'ask', 'query' => $query,
            'answer' => $html === '' ? $answer : '', 'html' => $html, 'sources' => true];
        $this->save($params, $state);

        return [
            'answer' => $html === '' ? $answer : '',
            'html' => $html,
            'question' => $query,
            'widgetid' => $widgetid,
            'sources' => true,
            'messages' => $messages,
            'progress' => self::progress_of($state),
        ];
    }

    /**
     * One of the bundled interactive demo pages, in the user's language.
     *
     * @param string $name The page's file name in assets/mock, without .html.
     * @param bool $de Whether the page is shown in German.
     */
    private static function page(string $name, bool $de): string {
        $file = dirname(__DIR__, 3) . '/assets/mock/' . $name . '.html';
        $html = is_file($file) ? (string) file_get_contents($file) : '';
        return str_replace('{{lang}}', $de ? 'de' : 'en', $html);
    }

    /**
     * Up to two questions from the sample bank, taken in turn and limited
     * to the requested question types, if any; an accounting exercise
     * comes as a spreadsheet task, as the brain does it. The questions go
     * into the stored feed.
     *
     * @param array $params Conversation parameters plus 'questiontypes'.
     * @return array{widgets: array, progress: array} The question widgets and the progress figures.
     */
    public function generate_practice_widget(array $params): array {
        $this->maybe_fail();
        $state = $this->load($params);

        $allowed = [];
        foreach ((array) ($params['questiontypes'] ?? []) as $types) {
            foreach ((array) $types as $type) {
                // The brain answers an accounting exercise with spreadsheet tasks.
                if ($type === didactics::TYPE_ACCOUNTING) {
                    $type = didactics::TYPE_TRADECOSTING;
                }
                $allowed[(string) $type] = true;
            }
        }
        $bank = self::question_bank(self::de($params));
        $widgets = [];
        $guard = 0;
        while (count($widgets) < 2 && $guard < 20) {
            $guard++;
            $index = (int) ($state['qcursor'] ?? 0) % count($bank);
            $state['qcursor'] = $index + 1;
            $question = $bank[$index];
            if ($allowed !== [] && !isset($allowed[$question['type']])) {
                continue;
            }
            $id = 'mock-q-' . substr(sha1(uniqid('', true)), 0, 10);
            $state['questions'][$id] = $question + ['state' => 'practice'];
            $widget = self::public_question($id, $question);
            $widgets[] = $widget;
            $state['feed'][] = $widget + ['kind' => 'practice', 'answered' => false, 'score' => null,
                'correct' => null, 'feedback' => '', 'useranswer' => '', 'useranswers' => [], 'answer' => '',
                'answers' => [], 'usertable' => [], 'answertable' => []];
        }
        $this->save($params, $state);

        return [
            'widgets' => $widgets,
            'progress' => self::progress_of($state),
        ];
    }

    /**
     * The next step of the sample learning path: the objectives, then three
     * stacks with a motivation between them, then the farewell. Once the
     * path is finished, the farewell comes again as a replay.
     *
     * @param array $params Conversation parameters with optional 'interactiontype'.
     * @return array{items: array, progress: array, replay: bool} Learn items, progress figures and the replay flag.
     */
    public function generate_learn_widget(array $params): array {
        $this->maybe_fail();
        $state = $this->load($params);
        $de = self::de($params);

        $items = [];
        $step = (int) ($state['lstep'] ?? 0);
        if ($step === 0) {
            $items[] = [
                'kind' => 'objectives',
                'id' => 'mock-objectives',
                'title' => $de ? 'Deine Lernziele' : 'Your learning goals',
                'message' => $de ? 'Wir bauen dein Wissen in **drei** kurzen Einheiten auf.'
                    : 'We build your knowledge in **three** short units.',
                'objectives' => [
                    [
                        'id' => 'g1',
                        'objective' => $de ? 'Grundbegriffe benennen' : 'Name the basic terms',
                        'taxonomylevel' => 'WISSEN',
                        'done' => false,
                    ],
                    [
                        'id' => 'g2',
                        'objective' => $de ? 'Zusammenhänge erklären' : 'Explain how things relate',
                        'taxonomylevel' => 'VERSTEHEN',
                        'done' => false,
                    ],
                    [
                        'id' => 'g3',
                        'objective' => $de ? 'Das Gelernte anwenden' : 'Apply what you learned',
                        'taxonomylevel' => 'ANWENDEN',
                        'done' => false,
                    ],
                ],
            ];
        } else if ($step > self::STACKS) {
            $items[] = [
                'kind' => 'complete',
                'id' => 'mock-complete',
                'title' => '',
                'text' => $de ? 'Du hast alle Lernziele dieser Demo **erreicht**.'
                    : 'You have **reached** every goal of this demo.',
            ];
            if (!empty($state['lcomplete'])) {
                // As Tarsus does once the path is finished: the same
                // farewell again (HTTP 409), nothing new.
                return ['items' => $items, 'progress' => [], 'replay' => true];
            }
        } else {
            if ($step > 1) {
                $items[] = [
                    'kind' => 'motivation',
                    'id' => 'mock-motivation-' . $step,
                    'title' => '',
                    'text' => $de ? 'Stark - weiter zum nächsten Ziel!' : 'Great - on to the next goal!',
                ];
            }
            $items[] = $this->mock_stack($state, $step, $de, ($params['interactiontype'] ?? '') === 'ai-driven');
        }
        if ($step > self::STACKS) {
            $state['lcomplete'] = true;
        }
        $state['lstep'] = $step + 1;
        foreach ($items as $item) {
            $state['feed'][] = $item;
        }
        $this->save($params, $state);

        return [
            'items' => $items,
            'progress' => self::progress_of($state),
            'replay' => false,
        ];
    }

    /**
     * One learning stack: four text slides (one with a drawing, one with a
     * photo, one with sound), an interactive page when the interaction is
     * AI-driven, and a check question.
     *
     * @param array $state The demo's state for this learner.
     * @param int $step Which stack of the demo course this is.
     * @param bool $de Whether the learner reads German.
     * @param bool $interactive Whether one slide is an interactive page.
     * @return array<string, mixed>
     */
    private function mock_stack(array &$state, int $step, bool $de, bool $interactive = false): array {
        $stackid = 'mock-stack-' . $step . '-' . substr(sha1(uniqid('', true)), 0, 6);
        $svg = 'data:image/svg+xml;base64,' . base64_encode(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 240 150"><rect width="240" height="150" rx="14" fill="#efeafb"/>'
            . '<circle cx="70" cy="75" r="34" fill="#8f88ec"/><rect x="122" y="48" width="86" height="14" rx="7" fill="#b2aef2"/>'
            . '<rect x="122" y="74" width="62" height="14" rx="7" fill="#cfcbf6"/>'
            . '<rect x="122" y="100" width="74" height="14" rx="7" fill="#dcd8f8"/></svg>'
        );
        $qid = 'mock-lq-' . substr(sha1(uniqid('', true)), 0, 10);
        $question = [
            'type' => 'singleChoiceQuestionWidget',
            'question' => $de ? 'Welche Aussage fasst Einheit ' . $step . ' richtig zusammen?'
                : 'Which statement sums up unit ' . $step . ' correctly?',
            'choices' => $de ? ['Kleine Schritte festigen Wissen', 'Wiederholung ist überflüssig']
                : ['Small steps consolidate knowledge', 'Repetition is pointless'],
            'correct' => $de ? 'Kleine Schritte festigen Wissen' : 'Small steps consolidate knowledge',
            'taxonomylevel' => 'VERSTEHEN',
            'difficultylevel' => 1,
        ];
        $state['questions'][$qid] = $question + ['state' => 'learn'];

        $pages = [];
        if ($interactive) {
            // AI-driven interaction: one slide is an interactive page.
            $pages[] = ['id' => $stackid . '-p', 'kind' => 'html', 'taxonomylevel' => 'ANWENDEN',
                'title' => $de ? 'Probiere es aus' : 'Try it yourself', 'text' => '', 'image' => '', 'imageposition' => 'right',
                'html' => self::page(['cylinder', 'speed', 'discharge'][$step % 3], $de)];
        }

        return [
            'kind' => 'stack',
            'id' => $stackid,
            'slides' => array_merge([
                ['id' => $stackid . '-1', 'kind' => 'text', 'taxonomylevel' => 'WISSEN',
                    'title' => $de ? 'Einheit ' . $step . ': Das Wichtigste' : 'Unit ' . $step . ': the essentials',
                    'text' => $de
                        ? "Micro-Learning teilt Wissen in **kurze Einheiten**.\n\n- eine Idee pro Folie\n- direkt anwendbar"
                        : "Micro-learning splits knowledge into **short units**.\n\n- one idea per slide\n- immediately applicable",
                    'image' => '', 'imageposition' => 'right'],
                ['id' => $stackid . '-2', 'kind' => 'text', 'taxonomylevel' => 'VERSTEHEN',
                    'title' => $de ? 'Warum es funktioniert' : 'Why it works',
                    'text' => $de ? "Kurze Einheiten passen in den Alltag und werden öfter wiederholt - so bleibt mehr hängen."
                        : "Short units fit into everyday work and get repeated more often - so more of it sticks.",
                    // A diagram goes above the text, as Tarsus places block diagrams.
                    'image' => $svg, 'imageposition' => 'top', 'audio' => ''],
                ['id' => $stackid . '-3', 'kind' => 'text', 'taxonomylevel' => 'VERSTEHEN',
                    'title' => $de ? 'Ein Bild aus dem Material' : 'A picture from the material',
                    'text' => $de ? "Bilder aus dem Kursmaterial kommen als JPEG und stehen neben dem Text."
                        : "Pictures from the course material come as JPEG and stand beside the text.",
                    'image' => 'data:image/jpeg;base64,' . self::JPEG,
                    'imageposition' => $step % 2 === 0 ? 'right' : 'left', 'audio' => ''],
                ['id' => $stackid . '-4', 'kind' => 'text', 'taxonomylevel' => 'WISSEN',
                    'title' => $de ? 'Zum Anhören' : 'To listen to',
                    'text' => $de ? "Diese Karte wird gesprochen." : "This card is spoken.",
                    'image' => '', 'imageposition' => 'right', 'audio' => 'data:audio/wav;base64,' . self::tone()],
            ], $pages, [
                ['id' => $qid, 'kind' => 'question', 'title' => '', 'text' => '', 'image' => '', 'imageposition' => 'right',
                    'question' => self::public_question($qid, $question) + ['kind' => 'practice', 'answered' => false,
                        'score' => null, 'correct' => null, 'feedback' => '', 'useranswer' => '', 'useranswers' => [],
                        'answer' => '', 'answers' => [], 'usertable' => [], 'answertable' => []]],
            ]),
        ];
    }

    /**
     * Mark an answer against the sample bank: a rule-of-three answer per
     * variable, a spreadsheet answer per asked cell, an open answer by its
     * keywords and length, any other by exact match (ignoring case). Points
     * are earned once per question, and the verdict goes into the stored
     * feed.
     *
     * @param array $params Conversation parameters plus 'widgetid', 'widgettype', 'state' and the answer.
     * @return array<string, mixed> The verdict and the progress figures.
     */
    public function evaluate_practice_answer(array $params): array {
        $this->maybe_fail();
        $state = $this->load($params);
        $de = self::de($params);

        $id = (string) ($params['widgetid'] ?? '');
        $question = $state['questions'][$id] ?? null;
        if (!is_array($question) || !isset($question['type'])) {
            // Unknown (e.g. after a reset, or answered before as unknown):
            // judge against the generic answer.
            $question = (array) $question + [
                'type' => (string) ($params['widgettype'] ?? ''),
                'correct' => 'Alpha',
                'choices' => [],
                'state' => (string) ($params['state'] ?? 'practice'),
            ];
        }
        $type = (string) $question['type'];
        $learn = ($params['state'] ?? '') === 'learn';

        $result = [
            'correct' => false,
            'score' => 0.0,
            'feedback' => '',
            'answer' => '',
            'choices' => [],
            'answers' => [],
            'usertable' => [],
            'answertable' => [],
        ];
        $stored = [];

        if ($type === 'crossMultiplicationQuestionWidget') {
            $given = [];
            foreach ((array) ($params['useranswers'] ?? []) as $entry) {
                $given[(string) ($entry['variable'] ?? '')] = trim((string) ($entry['answer'] ?? ''));
            }
            $right = 0;
            $answers = [];
            foreach ((array) $question['solution'] as $variable => $value) {
                $ok = self::same_number($given[$variable] ?? '', (string) $value);
                $right += $ok ? 1 : 0;
                $answers[] = ['variable' => $variable, 'answer' => (string) $value, 'iscorrect' => $ok, 'clarification' => ''];
            }
            $score = round($right / max(1, count($answers)) * 100, 2);
            $result['answers'] = $answers;
            $result['score'] = $score;
            $result['correct'] = $score >= 100;
            $result['feedback'] = $de ? $question['explain_de'] : $question['explain_en'];
            $stored = [
                'useranswers' => array_map(static fn($v, $k) => ['variable' => $k, 'answer' => $v], $given, array_keys($given)),
                'answers' => $answers,
            ];
        } else if ($type === 'tradeCostingQuestionWidget') {
            // The learner's table comes as rows of cell values in column order.
            $rows = array_values(array_map(
                static fn($row): array => array_values(array_map('strval', (array) $row)),
                (array) ($params['usertable'] ?? [])
            ));
            $right = 0;
            $asked = 0;
            $answertable = [];
            foreach (array_values((array) $question['solution']) as $i => $model) {
                $user = $rows[$i] ?? [];
                $rv = 0;
                $av = 0;
                if ($model['askrate']) {
                    $asked++;
                    $rv = self::same_number((string) ($user[1] ?? ''), $model['rate']) ? 1 : -1;
                    $right += $rv > 0 ? 1 : 0;
                }
                if ($model['askamount']) {
                    $asked++;
                    $av = self::same_number((string) ($user[2] ?? ''), $model['amount']) ? 1 : -1;
                    $right += $av > 0 ? 1 : 0;
                }
                $answertable[] = [
                    ['value' => (string) $model['position'], 'verdict' => 0],
                    ['value' => (string) $model['rate'], 'verdict' => $rv],
                    ['value' => (string) $model['amount'], 'verdict' => $av],
                ];
            }
            $score = round($right / max(1, $asked) * 100, 2);
            $result['score'] = $score;
            $result['correct'] = $score >= 100;
            $result['usertable'] = $rows;
            $result['answertable'] = $answertable;
            $result['feedback'] = $de ? $question['explain_de'] : $question['explain_en'];
            $stored = ['usertable' => $result['usertable'], 'answertable' => $answertable];
        } else if ($type === 'openQuestionWidget') {
            $given = trim((string) ($params['useranswer'] ?? ''));
            $score = 15.0;
            foreach ((array) $question['keywords'] as $keyword) {
                if (stripos($given, $keyword) !== false) {
                    $score += 35.0;
                }
            }
            $score = min(100.0, $score + min(15.0, mb_strlen($given) / 10));
            $result['score'] = round($score, 2);
            $result['correct'] = $score >= 100;
            $result['answer'] = $de ? $question['model_de'] : $question['model_en'];
            $result['feedback'] = ($score >= 50
                    ? ($de ? '**Gut erklärt.** ' : '**Well explained.** ')
                    : ($de ? '**Fast.** ' : '**Nearly.** '))
                . ($de ? $question['model_de'] : $question['model_en']);
            $stored = ['useranswer' => $given];
        } else {
            $given = trim((string) ($params['useranswer'] ?? ''));
            $correct = strcasecmp($given, (string) $question['correct']) === 0;
            $result['correct'] = $correct;
            $result['score'] = $correct ? 100.0 : 0.0;
            $result['answer'] = (string) $question['correct'];
            foreach ((array) ($question['choices'] ?? []) as $choice) {
                $result['choices'][] = [
                    'text' => (string) $choice,
                    'iscorrect' => strcasecmp((string) $choice, (string) $question['correct']) === 0,
                    'clarification' => '',
                ];
            }
            $result['feedback'] = $correct
                ? ($de ? '**Richtig!** Gut erkannt.' : '**Correct!** Well spotted.')
                : ($de ? '**Nicht ganz.** Richtig wäre: ' : '**Not quite.** The right answer is: ')
                    . self::label((string) $question['correct'], $de);
            $stored = ['useranswer' => $given];
        }

        // Earn points once per question.
        if (empty($question['answered'])) {
            $fraction = ((float) $result['score']) / 100;
            if ($learn) {
                $state['units'] = min(self::UNITS_TOTAL, (float) ($state['units'] ?? 0) + 3 * $fraction);
            } else {
                $state['xp'] = min(self::XP_TOTAL, (float) ($state['xp'] ?? 0) + 2 * $fraction);
            }
            $state['questions'][$id]['answered'] = true;
        }

        // Write the verdict into the stored feed so a reload shows it.
        $verdict = $stored + ['answered' => true, 'score' => $result['score'], 'correct' => $result['correct'],
            'feedback' => $result['feedback'], 'answer' => $result['answer']];
        foreach ($state['feed'] as &$item) {
            if (($item['kind'] ?? '') === 'practice' && ($item['id'] ?? '') === $id) {
                $item = array_merge($item, $verdict);
            }
            if (($item['kind'] ?? '') === 'stack') {
                foreach ($item['slides'] as &$slide) {
                    if (($slide['kind'] ?? '') === 'question' && ($slide['id'] ?? '') === $id) {
                        $slide['question'] = array_merge($slide['question'], $verdict);
                    }
                }
                unset($slide);
            }
        }
        unset($item);
        $this->save($params, $state);

        return $result + ['progress' => self::progress_of($state)];
    }

    /**
     * Read one page of the stored feed, newest page first.
     *
     * @param array $params Conversation parameters plus 'offset' and 'pagesize'.
     * @return array{items: array, rawcount: int, progress: array} Feed items, raw widget count and progress figures.
     */
    public function retrieve_feed(array $params): array {
        $this->maybe_fail();
        $state = $this->load($params);

        // Count widgets as the brain does: a stack weighs one per slide.
        $feed = $state['feed'];
        $offset = max(0, (int) ($params['offset'] ?? 0));
        $pagesize = max(1, (int) ($params['pagesize'] ?? 10));
        $weights = array_map(
            static fn($item) => ($item['kind'] ?? '') === 'stack' ? max(1, count($item['slides'] ?? [])) : 1,
            $feed
        );
        $total = array_sum($weights);
        // Newest page first: skip $offset widgets from the newest end.
        $end = $total - $offset;
        $start = max(0, $end - $pagesize);
        $page = [];
        $position = 0;
        $rawcount = 0;
        foreach ($feed as $index => $item) {
            $position += $weights[$index];
            // Each item belongs to the page holding its last widget, so a
            // stack never shows up on two pages.
            if ($position <= $start || $position > $end) {
                continue;
            }
            $page[] = $item;
            $rawcount += $weights[$index];
        }

        return [
            'items' => $page,
            'rawcount' => $end > 0 ? min($pagesize, $rawcount) : 0,
            'progress' => self::progress_of($state),
        ];
    }

    /**
     * What the demo brain charged between two Unix timestamps, made up
     * from the local ledger.
     *
     * @param int $start Start of the period (Unix timestamp).
     * @param int $end End of the period (Unix timestamp).
     * @return array{total: float, items: array<int, array{key: string, name: string, service: string, credits: float}>}
     *     The total and one item per service.
     */
    public function get_usage(int $start, int $end): array {
        $this->maybe_fail();
        // The demo brain charges one credit per request the local ledger
        // counted, split over the services the real usage report names.
        $rows = \mod_tarsuscoach\local\support\platform::db()->get_records_sql(
            'SELECT operation, COUNT(1) AS credits FROM {' . \mod_tarsuscoach\local\support\usage_meter::TABLE . '}'
            . ' WHERE timecreated >= ? AND timecreated <= ? GROUP BY operation',
            [$start, $end]
        );
        $services = [
            'answeredQuery' => ['Answered Search', 'search', 0],
            'questionGeneration' => ['Question Generation', 'assets', 0],
            'answerEvaluation' => ['Answer Evaluation', 'assets', 0],
            'bitsGeneration' => ['Nugget Generation', 'assets', 0],
            'audioGeneration' => ['Audio Generation', 'assets', 0],
            'audioTranscription' => ['Audio Transcription', 'activity', 0],
            'voiceCall' => ['Discuss Call Minutes', 'activity', 0],
        ];
        foreach ($rows as $row) {
            $op = (string) $row->operation;
            $credits = (int) $row->credits;
            $key = 'questionGeneration';
            if (strpos($op, 'voice') !== false) {
                $key = 'audioTranscription';
            } else if (strpos($op, 'discuss') !== false) {
                $key = 'voiceCall';
            } else if (strpos($op, 'ask') !== false) {
                $key = 'answeredQuery';
            } else if (strpos($op, 'eval') !== false || strpos($op, 'check') !== false) {
                $key = 'answerEvaluation';
            } else if (strpos($op, 'audio') !== false) {
                $key = 'audioGeneration';
            } else if (strpos($op, 'learn') !== false) {
                $key = 'bitsGeneration';
            }
            $services[$key][2] += $credits;
        }
        $items = [];
        $total = 0.0;
        foreach ($services as $key => [$name, $service, $credits]) {
            $items[] = ['key' => $key, 'name' => $name, 'service' => $service, 'credits' => (float) $credits];
            $total += $credits;
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * Remove one user's stored demo conversation in one activity context.
     *
     * @param string $contextid The brain-side conversation context id.
     * @param string $userid The pseudonymised user id.
     */
    public function reset_conversation(string $contextid, string $userid): void {
        $this->maybe_fail();
        config::set(self::key($contextid, $userid), null);
    }

    /**
     * A short chime in place of the spoken learning unit.
     *
     * @param array $params Conversation parameters with optional 'voice'.
     * @return array{audio: string, mimetype: string, voice: string, text: string} Base64 WAV, its type, voice and text.
     */
    public function generate_stack_audio(array $params): array {
        $this->maybe_fail();

        return [
            'audio' => self::tone(),
            'mimetype' => 'audio/wav',
            'voice' => (string) ($params['voice'] ?? 'Daniel'),
            'text' => self::de($params) ? 'Eine kurze Melodie als Platzhalter für die Audio-Erklärung.'
                : 'A short tune standing in for the audio explanation.',
        ];
    }

    /**
     * The bundled demo page of a live interaction, in the user's language
     * and with the coach's name.
     *
     * @param array $params Conversation parameters with optional 'robotname'.
     * @return array{page: string, progress: array<string, float>} The page and the progress figures.
     */
    public function start_discuss(array $params): array {
        $this->maybe_fail();
        $file = dirname(__DIR__, 3) . '/assets/mock/live.html';
        $page = is_file($file) ? (string) file_get_contents($file) : '';
        $page = str_replace(
            ['{{lang}}', '{{name}}'],
            [self::de($params) ? 'de' : 'en', htmlspecialchars((string) ($params['robotname'] ?? 'Tarsus'), ENT_QUOTES)],
            $page
        );
        return ['page' => $page, 'progress' => self::progress_of($this->load($params))];
    }

    /**
     * Seven sample sources covering every kind the browser shows: text, a
     * table, two pictures, audio, video and a question. The same for every
     * answer.
     *
     * @param array $params Not used; every answer gets the same samples.
     * @return array<int, array<string, mixed>> The sample bits.
     */
    public function get_references(array $params): array {
        $this->maybe_fail();
        $svg = base64_encode(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 120"><rect width="200" height="120" rx="12" fill="#e6f2e1"/>'
            . '<path d="M20 60 Q100 8 180 60 Q100 112 20 60z" fill="#7fbf6a"/>'
            . '<path d="M24 60H176" stroke="#4d8f3c" stroke-width="3"/></svg>'
        );
        $bits = [
            [
                'type' => 'text',
                'title' => 'Lehrbuch Biologie, Kapitel 4',
                'text' =>
                    'Chlorophyll a und b nehmen vor allem **blaues** und **rotes** Licht auf; grünes Licht wird kaum genutzt.',
            ],
            [
                'type' => 'table',
                'title' => 'Absorptionsmaxima',
                'text' => '',
                'rows' => [
                    ['Pigment', 'Blau', 'Rot'],
                    ['Chlorophyll a', '430 nm', '662 nm'],
                    ['Chlorophyll b', '453 nm', '642 nm'],
                ],
            ],
            [
                'type' => 'image',
                'title' => 'Blattquerschnitt',
                'text' => 'Aufbau eines Laubblatts.',
                'image' => 'data:image/svg+xml;base64,' . $svg,
            ],
            [
                'type' => 'image',
                'title' => 'Foto aus dem Material',
                'text' => '',
                'image' => 'data:image/jpeg;base64,' . self::JPEG,
            ],
            [
                'type' => 'audio',
                'title' => 'Vorlesung 3',
                'text' => '„… das grüne Licht wird kaum genutzt, es wird zurückgeworfen …“',
            ],
            [
                'type' => 'video',
                'title' => 'Fotosynthese einfach erklärt',
                'text' => '„… Chlorophyll a hat zwei Spitzen, eine im Blauen und eine im Roten …“',
            ],
            ['type' => 'question', 'title' => 'Fragenpool Kapitel 4', 'text' => "Warum erscheinen Blätter grün?

Grünes Licht wird reflektiert."],
        ];
        $out = [];
        foreach ($bits as $i => $bit) {
            $out[] = $bit + [
                'id' => 'mock-bit-' . $i,
                'subtitle' => '',
                'rows' => [],
                'image' => '',
                'sourceid' => '',
                'assetid' => '',
                'sourcetype' => '',
                'link' => '',
                'position' => (float) $i,
            ];
        }
        return $out;
    }

    /**
     * The figures of every given learner who has a stored demo
     * conversation in the context.
     *
     * @param string $contextid The brain-side conversation context id.
     * @param string[] $userids Pseudonymised user ids.
     * @return array<string, array<string, float>> User id => figures.
     */
    public function get_context_statistics(string $contextid, array $userids): array {
        $this->maybe_fail();
        $result = [];
        foreach ($userids as $userid) {
            $raw = config::fresh(self::key($contextid, (string) $userid));
            $state = $raw !== null ? json_decode($raw, true) : null;
            if (is_array($state) && !empty($state['feed'])) {
                $result[(string) $userid] = self::progress_of($state + ['xp' => 0.0, 'units' => 0.0]);
            }
        }
        return $result;
    }

    /**
     * A made-up growth of one learner's experience points and learning
     * units, in percent, from nothing to today's figures over the period.
     *
     * @param string $contextid The brain-side conversation context id.
     * @param string $userid The pseudonymised user id.
     * @param int $start Start of the period (Unix timestamp).
     * @param int $end End of the period (Unix timestamp).
     * @return array{xp: array<int, array{x: int, y: float}>, units: array<int, array{x: int, y: float}>} Points per series.
     */
    public function get_user_analytics(string $contextid, string $userid, int $start, int $end): array {
        $this->maybe_fail();
        $raw = config::fresh(self::key($contextid, $userid));
        $state = $raw !== null ? json_decode($raw, true) : null;
        $figures = self::progress_of(is_array($state) ? $state + ['xp' => 0.0, 'units' => 0.0] : ['xp' => 0.0, 'units' => 0.0]);
        $xp = $figures['totalxp'] > 0 ? $figures['earnedxp'] / $figures['totalxp'] * 100 : 0.0;
        $units = $figures['totalunits'] > 0 ? $figures['earnedunits'] / $figures['totalunits'] * 100 : 0.0;
        // A demo growth: four steps from nothing to today's figure.
        $series = static function (float $target) use ($start, $end): array {
            $points = [];
            foreach ([0.0, 0.3, 0.55, 0.8, 1.0] as $i => $share) {
                $points[] = ['x' => (int) ($start + ($end - $start) * $share), 'y' => round($target * ($i / 4), 2)];
            }
            return $points;
        };
        return ['xp' => $series($xp), 'units' => $series($units)];
    }

    // ------------------------------------------------------------------
    // State.

    /**
     * The settings key that one learner's demo conversation in one context
     * is stored under.
     *
     * @param string $contextid The brain-side conversation context id.
     * @param string $userid The pseudonymised user id.
     * @return string The settings key.
     */
    private static function key(string $contextid, string $userid): string {
        return 'mock_' . sha1($contextid . '|' . $userid);
    }

    /**
     * Read the learner's stored demo conversation, with defaults for what
     * is missing.
     *
     * @param array $params Conversation parameters; 'contextid' and 'userid' are read.
     * @return array<string, mixed> The stored state.
     */
    private function load(array $params): array {
        $raw = config::fresh(self::key((string) ($params['contextid'] ?? ''), (string) ($params['userid'] ?? '')));
        $state = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($state)) {
            $state = [];
        }
        $state += ['feed' => [], 'questions' => [], 'xp' => 0.0, 'units' => 0.0, 'lstep' => 0, 'qcursor' => 0];
        return $state;
    }

    /**
     * Store the learner's demo conversation, keeping only the last 300
     * feed items.
     *
     * @param array $params Conversation parameters; 'contextid' and 'userid' are read.
     * @param array $state The state to store.
     */
    private function save(array $params, array $state): void {
        // Keep the stored history bounded.
        if (count($state['feed']) > 300) {
            $state['feed'] = array_slice($state['feed'], -300);
        }
        config::set(
            self::key((string) ($params['contextid'] ?? ''), (string) ($params['userid'] ?? '')),
            config::bmp((string) json_encode($state, JSON_UNESCAPED_UNICODE))
        );
    }

    /**
     * The progress figures of a stored state: practice progress from the
     * experience points, learn progress from the learning units (full once
     * the path is finished), and their average.
     *
     * @param array $state The stored state.
     * @return array<string, float> The progress figures.
     */
    private static function progress_of(array $state): array {
        $xp = round((float) ($state['xp'] ?? 0), 2);
        $units = round((float) ($state['units'] ?? 0), 2);
        $practice = round($xp / self::XP_TOTAL * 100, 2);
        $learn = !empty($state['lcomplete']) ? 100.0 : round($units / self::UNITS_TOTAL * 100, 2);
        return [
            'earnedxp' => $xp,
            'totalxp' => self::XP_TOTAL,
            'earnedunits' => $units,
            'totalunits' => self::UNITS_TOTAL,
            'practiceprogress' => $practice,
            'learnprogress' => $learn,
            'progress' => round(($practice + $learn) / 2, 2),
        ];
    }

    /**
     * Whether to answer in German: the user's language is German. Without
     * a language the demo answers in English.
     *
     * @param array $params Conversation parameters with optional 'userlanguage'.
     * @return bool True for German.
     */
    private static function de(array $params): bool {
        return ($params['userlanguage'] ?? 'en') === 'de';
    }

    /**
     * A true/false answer as a word in the user's language; any other
     * answer as it is.
     *
     * @param string $value The answer.
     * @param bool $de Whether the user's language is German.
     * @return string The answer as shown.
     */
    private static function label(string $value, bool $de): string {
        if ($value === 'true') {
            return $de ? 'Wahr' : 'True';
        }
        if ($value === 'false') {
            return $de ? 'Falsch' : 'False';
        }
        return $value;
    }

    /**
     * Whether a learner's number matches the model one within 0.01.
     * Spaces, € and % are ignored; a decimal comma and thousands dots
     * (1.234,5) are read as well.
     *
     * @param string $given The learner's answer.
     * @param string $expected The model answer.
     * @return bool True when both are numbers and match.
     */
    private static function same_number(string $given, string $expected): bool {
        $normalise = static function (string $value): ?float {
            $value = str_replace([' ', '€', '%', "\u{00a0}"], '', $value);
            if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $value)) {
                $value = str_replace(['.', ','], ['', '.'], $value);
            } else {
                $value = str_replace(',', '.', $value);
            }
            return is_numeric($value) ? (float) $value : null;
        };
        $a = $normalise($given);
        $b = $normalise($expected);
        return $a !== null && $b !== null && abs($a - $b) < 0.01;
    }

    /**
     * The learner-facing shape of a bank question (no solution).
     *
     * @param string $id The question's id.
     * @param array $question
     * @return array<string, mixed>
     */
    private static function public_question(string $id, array $question): array {
        // A task table as Tarsus sends it: rows of cells under named
        // columns, '?' where the learner fills in.
        $table = [];
        foreach ((array) ($question['solution'] ?? []) as $row) {
            if (is_array($row) && isset($row['position'])) {
                $table[] = [
                    ['value' => (string) $row['position'], 'ask' => false],
                    ['value' => $row['askrate'] ? '?' : (string) $row['rate'], 'ask' => (bool) $row['askrate']],
                    ['value' => $row['askamount'] ? '?' : (string) $row['amount'], 'ask' => (bool) $row['askamount']],
                ];
            }
        }
        return [
            'id' => $id,
            'type' => (string) $question['type'],
            'question' => (string) $question['question'],
            'choices' => array_values((array) ($question['choices'] ?? [])),
            'variables' => $question['type'] === 'crossMultiplicationQuestionWidget'
                ? array_keys((array) $question['solution']) : [],
            'table' => $table,
            'columns' => $table !== [] ? (array) ($question['columns'] ?? ['Position', 'Satz', 'Betrag']) : [],
            'taxonomylevel' => (string) ($question['taxonomylevel'] ?? 'WISSEN'),
            'difficultylevel' => (int) ($question['difficultylevel'] ?? 1),
        ];
    }

    /**
     * A small bank covering every supported question type.
     *
     * @param bool $de Whether the questions are in German.
     * @return array<int, array<string, mixed>>
     */
    private static function question_bank(bool $de): array {
        return [
            [
                'type' => 'singleChoiceQuestionWidget',
                'question' => $de ? 'Welcher Planet wird als der **Rote Planet** bezeichnet?'
                    : 'Which planet is known as the **Red Planet**?',
                'choices' => $de ? ['Venus', 'Mars', 'Jupiter', 'Merkur'] : ['Venus', 'Mars', 'Jupiter', 'Mercury'],
                'correct' => 'Mars',
                'taxonomylevel' => 'WISSEN',
                'difficultylevel' => 1,
            ],
            [
                'type' => 'trueFalseQuestionWidget',
                'question' => $de ? 'Wasser siedet auf Meereshöhe bei 100 °C.' : 'At sea level, water boils at 100 °C.',
                'choices' => ['true', 'false'],
                'correct' => 'true',
                'taxonomylevel' => 'WISSEN',
                'difficultylevel' => 1,
            ],
            [
                'type' => 'crossMultiplicationQuestionWidget',
                'question' => $de
                    ? '3 Personen streichen einen Zaun in 6 Stunden. Wie lange brauchen 2 Personen (t2)'
                        . ' und wie lange 9 Personen (t9)?'
                    : '3 people paint a fence in 6 hours. How long do 2 people need (t2), and how long 9 people (t9)?',
                'solution' => ['t2' => '9', 't9' => '2'],
                'explain_de' => 'Antiproportional: 3 · 6 = 18 Personenstunden, also t2 = 18 / 2 = 9 h und t9 = 18 / 9 = 2 h.',
                'explain_en' => 'Inversely proportional: 3 · 6 = 18 person-hours, so t2 = 18 / 2 = 9 h and t9 = 18 / 9 = 2 h.',
                'taxonomylevel' => 'ANWENDEN',
                'difficultylevel' => 2,
            ],
            [
                'type' => 'openQuestionWidget',
                'question' => $de ? 'Erkläre in ein bis zwei Sätzen, warum der Himmel blau erscheint.'
                    : 'Explain in one or two sentences why the sky looks blue.',
                'keywords' => ['streu', 'scatter', 'rayleigh'],
                'model_de' => 'Kurzwelliges blaues Licht wird an den Luftmolekülen stärker **gestreut**'
                    . ' als langwelliges rotes (Rayleigh-Streuung).',
                'model_en' => 'Short-wave blue light is **scattered** by air molecules much more'
                    . ' than long-wave red light (Rayleigh scattering).',
                'taxonomylevel' => 'VERSTEHEN',
                'difficultylevel' => 3,
            ],
            [
                'type' => 'tradeCostingQuestionWidget',
                'question' => $de ? 'Berechne Rabatt und Zieleinkaufspreis.'
                    : 'Work out the discount and the target purchase price.',
                'columns' => $de ? ['Position', 'Satz', 'Betrag'] : ['Position', 'Rate', 'Amount'],
                'solution' => [
                    [
                        'position' => $de ? 'Listeneinkaufspreis' : 'List price',
                        'rate' => '',
                        'amount' => '1000',
                        'askrate' => false,
                        'askamount' => false,
                    ],
                    [
                        'position' => $de ? '- Rabatt' : '- Discount',
                        'rate' => '10',
                        'amount' => '100',
                        'askrate' => false,
                        'askamount' => true,
                    ],
                    [
                        'position' => $de ? '= Zieleinkaufspreis' : '= Target price',
                        'rate' => '',
                        'amount' => '900',
                        'askrate' => false,
                        'askamount' => true,
                    ],
                ],
                'explain_de' => '10 % von 1000 € sind 100 €; 1000 € - 100 € = 900 €.',
                'explain_en' => '10 % of 1000 is 100; 1000 - 100 = 900.',
                'taxonomylevel' => 'ANWENDEN',
                'difficultylevel' => 2,
            ],
            [
                'type' => 'singleChoiceQuestionWidget',
                'question' => $de ? 'Was ergibt $7 \\cdot 8$?' : 'What is $7 \\cdot 8$?',
                'choices' => ['54', '56', '64', '48'],
                'correct' => '56',
                'taxonomylevel' => 'WISSEN',
                'difficultylevel' => 1,
            ],
        ];
    }

    /**
     * A short, quiet two-tone chime as a base64 WAV, so the narration
     * control has something audible to play in demo mode.
     */
    private static function tone(): string {
        $rate = 16000;
        $samples = '';
        $length = (int) ($rate * 1.2);
        for ($i = 0; $i < $length; $i++) {
            $t = $i / $rate;
            $frequency = $t < 0.6 ? 523.25 : 659.25;
            $envelope = min(1.0, $i / 400) * max(0.0, 1 - ($t - ($t < 0.6 ? 0 : 0.6)) / 0.6);
            $value = (int) (sin(2 * M_PI * $frequency * $t) * 3000 * $envelope);
            $samples .= pack('v', $value & 0xffff);
        }
        $header = 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
            . 'data' . pack('V', strlen($samples));
        return base64_encode($header . $samples);
    }
}
