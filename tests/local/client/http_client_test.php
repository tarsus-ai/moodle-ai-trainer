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

use mod_tarsuscoach\local\support\budget;
use mod_tarsuscoach\local\support\config;

#[\PHPUnit\Framework\Attributes\CoversClass(http_client::class)]
/**
 * The HTTP client of Tarsus, through Moodle's curl class (its answers
 * mocked; no request leaves the test).
 *
 * @package    mod_tarsuscoach
 * @category   test
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_tarsuscoach\local\client\http_client
 */
final class http_client_test extends \advanced_testcase {
    #[\Override]
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        parent::setUpBeforeClass();
    }

    /**
     * A client of a made-up Tarsus.
     *
     * @return http_client
     */
    private function client(): http_client {
        return new http_client('https://tarsus.example.org', 'your-api-key', 'your-brain-id');
    }

    /**
     * The brains of the account, read from Tarsus's answer; entries that
     * are not brains are left out.
     */
    public function test_list_brains(): void {
        $this->resetAfterTest();
        \curl::mock_response(json_encode(['awareness' => ['brain_ids' => [
            ['_id' => 'brain-1', 'active' => true, 'brainLanguage' => 'de', 'brainTag' => 'default',
                'brainCreatedDateTime' => 1700000000],
            ['_id' => 'brain-2'],
            'not a brain',
            ['active' => true],
        ]]]));

        $brains = $this->client()->list_brains();

        $this->assertSame([
            ['brainid' => 'brain-1', 'active' => true, 'language' => 'de', 'tag' => 'default', 'timecreated' => 1700000000],
            ['brainid' => 'brain-2', 'active' => false, 'language' => '', 'tag' => '', 'timecreated' => 0],
        ], $brains);
    }

    /**
     * A server Moodle's security settings block is a configuration error,
     * and no request is sent.
     */
    public function test_blocked_host(): void {
        $this->resetAfterTest();
        set_config('curlsecurityblockedhosts', 'tarsus.example.org');
        try {
            $this->client()->list_brains();
            $this->fail('A blocked server must not be called.');
        } catch (configuration_exception $e) {
            $this->assertSame('err_urlblocked', $e->langkey);
        }
        // Moodle reports the blocked address itself (a debugging message in tests).
        $this->resetDebugging();
    }

    /**
     * A client of a made-up Tarsus that shows the limit fields of a call.
     *
     * @return http_client
     */
    private function limited_client(): http_client {
        return new class ('https://tarsus.example.org', 'your-api-key', 'your-brain-id') extends http_client {
            /**
             * The fields of a call to $path after the month's limit is added.
             *
             * @param string $path The API path.
             * @param array $params The form fields.
             * @return array
             */
            public function limits(string $path, array $params): array {
                return $this->limit_fields($path, $params);
            }
        };
    }

    /**
     * Every generation call sends adaptive_language: 'true' only when the
     * activity has it, 'false' otherwise; every other field stays as it was.
     */
    public function test_generation_fields_carry_adaptive_language(): void {
        $this->resetAfterTest();
        $fields = new \ReflectionMethod(http_client::class, 'generation_fields');
        $client = $this->client();
        $params = ['contextid' => 'context-1', 'visualaccessibility' => true, 'anticheat' => true, 'resourceids' => ['r-1']];

        foreach (['ask', 'discuss', 'practice', 'learn'] as $state) {
            $absent = $fields->invoke($client, $params, $state);
            $off = $fields->invoke($client, $params + ['adaptivelanguage' => false], $state);
            $on = $fields->invoke($client, $params + ['adaptivelanguage' => true], $state);

            $this->assertSame('false', $absent['adaptive_language'], $state);
            $this->assertSame($absent, $off, $state);
            $this->assertSame('true', $on['adaptive_language'], $state);
            $this->assertSame('true', $on['visual_accessibility'], $state);
            $this->assertSame('true', $on['anti_cheat'], $state);
            unset($absent['adaptive_language'], $on['adaptive_language']);
            $this->assertSame($absent, $on, $state . ': nothing else changes');
        }
    }

    /**
     * A call that costs AI credits carries the month's limit, counted from
     * the first of the month like the brain figure, up to now.
     */
    public function test_a_call_that_costs_credits_carries_the_limit(): void {
        $this->resetAfterTest();
        config::set('monthly_limit', '500');
        $fields = ['state' => 'ask', 'brain_id' => 'your-brain-id', 'api_key' => 'your-api-key'];

        $sent = $this->limited_client()->limits('/api/t0/activity/generate/next/widgets', $fields);

        $this->assertSame($fields + ['max_ai_credits' => '500', 'start_timestamp' => (string) budget::month_start()], $sent);
        $this->assertArrayNotHasKey('end_timestamp', $sent);
    }

    /**
     * Every call that costs AI credits carries it; every other call sends
     * what it sent before.
     */
    public function test_only_calls_that_cost_credits_carry_the_limit(): void {
        $this->resetAfterTest();
        config::set('monthly_limit', '500');
        $fields = ['state' => 'ask'];
        $paid = [
            '/api/t0/activity/generate/next/widgets',
            '/api/t0/activity/generate/audio/explainer/stack',
            '/api/t0/activity/evaluate/open-question/widget',
            '/api/t0/activity/evaluate/cross-multiplication-question/widget',
            '/api/t0/activity/evaluate/trade-costing-question/widget',
        ];
        $this->assertSame($paid, http_client::CREDIT_PATHS);
        foreach ($paid as $path) {
            $this->assertSame('500', $this->limited_client()->limits($path, $fields)['max_ai_credits'] ?? null, $path);
        }
        $free = [
            '/api/t0/activity/retrieve/next/widgets',
            '/api/t0/activity/evaluate/single-choice-question/widget',
            '/api/t0/activity/evaluate/true-false-question/widget',
            '/api/t0/activity/retrieve/widget/references',
            '/api/t0/activity/retrieve/user/analytics',
            '/api/t0/activity/reset/user/widgets',
            'awareness/get/usage',
            'access/track/text-bits',
        ];
        foreach ($free as $path) {
            $this->assertSame($fields, $this->limited_client()->limits($path, $fields), $path);
        }
    }

    /**
     * Without a limit (0) nothing is added; until one is set, the package's
     * included credits bound the spending, as the plugin's own check does.
     */
    public function test_no_limit_and_the_default_limit(): void {
        $this->resetAfterTest();
        $fields = ['state' => 'ask'];
        $path = '/api/t0/activity/generate/next/widgets';

        config::set('monthly_limit', '0');
        $this->assertSame($fields, $this->limited_client()->limits($path, $fields));

        config::set('monthly_limit', null);
        config::set('plan_credits', '2500');
        config::reset();
        $this->assertSame(2500, budget::limit());
        $this->assertSame('2500', $this->limited_client()->limits($path, $fields)['max_ai_credits']);

        config::set('monthly_limit', '800');
        $sent = $this->limited_client()->limits($path, $fields);
        $this->assertSame('800', $sent['max_ai_credits'], 'a raised limit counts at once');
    }

    /**
     * Without a server, nothing is sent.
     */
    public function test_not_configured(): void {
        $this->resetAfterTest();
        try {
            (new http_client('', 'your-api-key', 'your-brain-id'))->list_brains();
            $this->fail('There is no server to call.');
        } catch (configuration_exception $e) {
            $this->assertSame('err_notconfigured', $e->langkey);
        }
    }
}
