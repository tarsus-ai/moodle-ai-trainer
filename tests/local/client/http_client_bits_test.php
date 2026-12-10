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

/**
 * The knowledge blocks in the HTTP client of Tarsus: what each call
 * sends and how the answers are read (answers mocked; no request leaves
 * the test).
 *
 * @package    mod_tarsuscoach
 * @category   test
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_tarsuscoach\local\client\http_client
 */
#[\PHPUnit\Framework\Attributes\CoversClass(http_client::class)]
final class http_client_bits_test extends \advanced_testcase {
    /** A tiny PNG picture, as image blocks carry pictures. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    #[\Override]
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        parent::setUpBeforeClass();
    }

    /**
     * A client of a made-up Tarsus that notes what each call sends.
     *
     * @return http_client
     */
    private function client(): http_client {
        return new class ('https://tarsus.example.org', 'your-api-key', 'your-brain-id') extends http_client {
            /** @var array<int, array{0: string, 1: array}> The calls: API path and form fields. */
            public array $sent = [];

            /**
             * Note the call, then add the limit fields as the client does.
             *
             * @param string $path The API path.
             * @param array $params The form fields.
             * @return array
             */
            protected function limit_fields(string $path, array $params): array {
                $this->sent[] = [$path, $params];
                return parent::limit_fields($path, $params);
            }
        };
    }

    /**
     * A page of blocks: in the order of the material, pictures and
     * changed blocks recognised, entries that are not blocks left out.
     */
    public function test_list_bits(): void {
        $this->resetAfterTest();
        \curl::mock_response(json_encode(['access' => ['offset' => 'next-page', 'bits' => [
            ['id' => 'bit-2', 'type' => 'text', 'title' => 'Second', 'text' => 'Two', 'redacted' => true,
                'metadata' => ['sourceId' => 'res-1', 'bitPositionInSource' => 2]],
            ['id' => 'bit-3', 'type' => 'image', 'text' => '@BLANK', 'data' => ['content' => self::PNG, 'extension' => 'png'],
                'metadata' => ['sourceId' => 'res-1', 'bitPositionInSource' => 3]],
            ['id' => 'bit-1', 'payload' => ['type' => 'text', 'title' => '', 'text' => 'One',
                'metadata' => ['sourceId' => 'res-1', 'bitPositionInSource' => 1]]],
            'not a block',
            ['type' => 'text', 'text' => 'A block without an id'],
        ]]]));
        $client = $this->client();

        $page = $client->list_bits('res-1', '', 50);

        $this->assertSame('next-page', $page['offset']);
        $this->assertSame(['bit-1', 'bit-2', 'bit-3'], array_column($page['bits'], 'id'));
        $this->assertSame([
            'id' => 'bit-2',
            'type' => 'text',
            'title' => 'Second',
            'text' => 'Two',
            'image' => '',
            'position' => 2.0,
            'edited' => true,
            'sourceid' => 'res-1',
        ], $page['bits'][1]);
        $this->assertFalse($page['bits'][0]['edited']);
        $this->assertSame('', $page['bits'][2]['text']);
        $this->assertSame('data:image/png;base64,' . self::PNG, $page['bits'][2]['image']);

        $this->assertSame('access/retrieve/resource-bits', $client->sent[0][0]);
        $this->assertSame('res-1', $client->sent[0][1]['resource_id']);
        $this->assertSame('your-brain-id', $client->sent[0][1]['brain_id']);
        $this->assertSame('50', $client->sent[0][1]['limit']);
        $this->assertArrayNotHasKey('offset', $client->sent[0][1]);
    }

    /**
     * A later page starts where the last one ended; an answer without
     * blocks is an empty page.
     */
    public function test_list_bits_later_page(): void {
        $this->resetAfterTest();
        \curl::mock_response(json_encode(['access' => []]));
        $client = $this->client();

        $page = $client->list_bits('res-1', 'next-page', 50);

        $this->assertSame(['bits' => [], 'offset' => ''], $page);
        $this->assertSame('next-page', $client->sent[0][1]['offset']);
    }

    /**
     * Blocks are looked up by id, each id once; without ids nothing is sent.
     */
    public function test_find_bits(): void {
        $this->resetAfterTest();
        // Should a request go out by mistake, Moodle refuses it.
        set_config('curlsecurityblockedhosts', 'tarsus.example.org');
        $client = $this->client();
        $this->assertSame([], $client->find_bits(['', '']));
        $this->assertSame([], $client->sent);

        set_config('curlsecurityblockedhosts', '');
        \curl::mock_response(json_encode(['access' => ['bits' => [
            ['id' => 'bit-1', 'type' => 'text', 'text' => 'One', 'metadata' => ['sourceId' => 'res-1']],
        ]]]));

        $found = $client->find_bits(['bit-1', 'bit-1', 'bit-9']);

        $this->assertSame(['bit-1'], array_column($found, 'id'));
        $this->assertSame('res-1', $found[0]['sourceid']);
        $this->assertSame('access/retrieve/selected-bits', $client->sent[0][0]);
        $this->assertSame('["bit-1","bit-9"]', $client->sent[0][1]['bit_ids']);
    }

    /**
     * A changed block comes back as the brain filed it.
     */
    public function test_edit_bit(): void {
        $this->resetAfterTest();
        \curl::mock_response(json_encode(['access' => ['bit' => [
            'id' => 'bit-new', 'type' => 'text', 'title' => 'Title', 'text' => 'Text', 'redacted' => true,
            'metadata' => ['sourceId' => 'res-1', 'bitPositionInSource' => 4],
        ]]]));
        $client = $this->client();

        $bit = $client->edit_bit('bit-old', 'Title', 'Text');

        $this->assertSame('bit-new', $bit['id']);
        $this->assertTrue($bit['edited']);
        $this->assertSame('access/edit/bit', $client->sent[0][0]);
        $sent = $client->sent[0][1];
        $this->assertSame(['bit-old', 'Title', 'Text'], [$sent['bit_id'], $sent['title'], $sent['text']]);
    }

    /**
     * An answer without the block is an error, not an empty block.
     */
    public function test_edit_bit_malformed(): void {
        $this->resetAfterTest();
        \curl::mock_response(json_encode(['access' => []]));

        $this->expectException(transport_exception::class);
        $this->client()->edit_bit('bit-old', 'Title', 'Text');
    }

    /**
     * A deletion counts only when Tarsus confirms it.
     */
    public function test_delete_bit(): void {
        $this->resetAfterTest();
        $client = $this->client();

        \curl::mock_response(json_encode(['access' => ['bit' => ['deleted' => true]]]));
        $this->assertTrue($client->delete_bit('bit-1', 'res-1'));
        $this->assertSame('access/delete/bit', $client->sent[0][0]);
        $this->assertSame(['bit-1', 'res-1'], [$client->sent[0][1]['bit_id'], $client->sent[0][1]['resource_id']]);

        \curl::mock_response(json_encode(['access' => ['bit' => ['deleted' => 'yes']]]));
        $this->assertFalse($client->delete_bit('bit-1', 'res-1'));
    }

    /**
     * A block as the panel shows it: from either form the brain sends,
     * pictures only from safe sources.
     */
    public function test_block_item(): void {
        $picture = 'https://example.org/a.png';
        $this->assertSame('', http_client::block_item(['id' => 'b', 'type' => 'image', 'url' => 'javascript:alert(1)'])['image']);
        $this->assertSame($picture, http_client::block_item(['id' => 'b', 'type' => 'image', 'url' => $picture])['image']);
        $this->assertSame('', http_client::block_item(['id' => 'b', 'type' => 'text', 'url' => $picture])['image']);
        $item = http_client::block_item(['id' => 7, 'text' => ['not', 'text']]);
        $this->assertSame('7', $item['id']);
        $this->assertSame('text', $item['type']);
        $this->assertFalse($item['edited']);
        $this->assertSame(0.0, $item['position']);
    }
}
