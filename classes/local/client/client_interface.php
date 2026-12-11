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
 * Stable Tarsus client contract.
 *
 * Everything outside the client layer depends on this interface, never on
 * a concrete client. A deterministic mock backs it in mock mode; the HTTP
 * client speaks to the live brain.
 *
 * Nothing here estimates what a call costs: Tarsus records that in the
 * brain's usage ({@see get_usage()}), the only figure the plugin uses.
 *
 * @package    mod_tarsuscoach
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface client_interface
{
    /** Maximum resource ids accepted by one batch status check. */
    public const BATCH_LIMIT = 10;

    /** Question widget types the practice mode supports. */
    public const QUESTION_WIDGET_TYPES = [
        'singleChoiceQuestionWidget',
        'trueFalseQuestionWidget',
        'openQuestionWidget',
        'crossMultiplicationQuestionWidget',
        'tradeCostingQuestionWidget',
    ];

    /**
     * Track (index) a resource into the brain.
     *
     * @param array $resource Resource payload (type, resource_id, context_id, title, text|url|file).
     * @return array<string, mixed> Result with at least 'status' and optional 'bitref'.
     */
    public function track_resource(array $resource): array;

    /**
     * Untrack (remove) one or more resources from the brain.
     *
     * @param string[] $resourceids
     * @return array<string, string> Per-resource removal result.
     */
    public function untrack_resource(array $resourceids): array;

    /**
     * Untrack every resource filed under the given assets (one asset is one
     * ILIAS course or group).
     *
     * @param string[] $assetids
     * @return array<string, string>
     */
    public function untrack_assets(array $assetids): array;

    /**
     * Brain-side status of one tracked resource.
     *
     * @param string $resourceid The resource id.
     * @return array<string, mixed> Result with at least 'status'.
     */
    public function get_resource_status(string $resourceid): array;

    /**
     * Brain-side status of many resources, chunked by BATCH_LIMIT.
     *
     * @param string[] $resourceids
     * @return array<string, array{status: string, tracked: bool, brainstatus: string}>
     */
    public function check_tracked_resources(array $resourceids): array;

    /**
     * Every brain the configured API key can reach.
     *
     * @return array<int, array{brainid: string, active: bool, language: string, tag: string, timecreated: int}>
     */
    public function list_brains(): array;

    /**
     * The voices the brain can read aloud with.
     *
     * @return array<int, array{alias: string, country: string, gender: string}>
     */
    public function list_voices(): array;

    /**
     * What the brain charged between two Unix timestamps, as the brain
     * reports it (credits may be fractions).
     *
     * @param int $start Start of the period, as a Unix timestamp.
     * @param int $end End of the period, as a Unix timestamp.
     * @return array{total: float, items: array<int, array{key: string, name: string, service: string, credits: float}>}
     */
    public function get_usage(int $start, int $end): array;

    /**
     * Ask the activity chat and return the assistant's answer. A spoken
     * question travels as 'audiofile' (a local path), 'audiomimetype' and
     * 'audioname' instead of 'query'.
     *
     * @param array $params conversation parameters incl. 'query', 'replytostack', 'replytowidget'.
     * @return array{answer: string, html: string, question: string, widgetid: string, sources: bool,
     *     messages: array<int, array{title: string, text: string}>, progress: array<string, float>}
     */
    public function generate_widgets(array $params): array;

    /**
     * Start a live interaction (state discuss) and return its page.
     *
     * @param array $params conversation parameters plus optional 'voice'.
     * @return array{page: string, progress: array<string, float>}
     */
    public function start_discuss(array $params): array;

    /**
     * The source bits of one answer, in the order of their material.
     *
     * @param array $params contextid, userid, state, widgetid
     * @return array<int, array<string, mixed>>
     */
    public function get_references(array $params): array;

    /**
     * Every given learner's figures in one context.
     *
     * @param string $contextid The brain-side conversation context id.
     * @param string[] $userids Pseudonymised user ids.
     * @return array<string, array<string, float>> User id => figures.
     */
    public function get_context_statistics(string $contextid, array $userids): array;

    /**
     * How one learner's experience points and learning units grew.
     *
     * @param string $contextid The brain-side conversation context id.
     * @param string $userid The pseudonymised user id.
     * @param int $start Start of the period, as a Unix timestamp.
     * @param int $end End of the period, as a Unix timestamp.
     * @return array{xp: array<int, array{x: int, y: float}>, units: array<int, array{x: int, y: float}>}
     */
    public function get_user_analytics(string $contextid, string $userid, int $start, int $end): array;

    /**
     * Generate the next practice question widgets (Test knowledge).
     *
     * @param array $params
     * @return array{widgets: array, progress: array}
     */
    public function generate_practice_widget(array $params): array;

    /**
     * Generate the next learning unit (Build knowledge). 'replay' is true
     * when Tarsus sent a widget again (HTTP 409) instead of a new one.
     *
     * @param array $params
     * @return array{items: array, progress: array, replay: bool}
     */
    public function generate_learn_widget(array $params): array;

    /**
     * Evaluate a learner's answer to a question widget.
     *
     * @param array $params
     * @return array<string, mixed>
     */
    public function evaluate_practice_answer(array $params): array;

    /**
     * Read one page of the interleaved activity feed back from the brain.
     *
     * @param array $params
     * @return array{items: array, rawcount: int, progress: array}
     */
    public function retrieve_feed(array $params): array;

    /**
     * Erase one user's conversation in one activity context.
     *
     * @param string $contextid The brain-side conversation context id.
     * @param string $userid The pseudonymised user id.
     */
    public function reset_conversation(string $contextid, string $userid): void;

    /**
     * Have the brain read one learning unit (stack) aloud.
     *
     * @param array $params
     * @return array{audio: string, mimetype: string, voice: string, text: string}
     */
    public function generate_stack_audio(array $params): array;

    /**
     * One page of the blocks (bits) the brain made from a resource, and
     * where the next page starts.
     *
     * @param string $resourceid The resource.
     * @param string $offset Where the page starts: '' for the first page, else the offset of the page before.
     * @param int $limit At most this many blocks.
     * @return array{bits: array<int, array<string, mixed>>, offset: string} The blocks
     *         ({@see http_client::block_item()}); offset '' after the last page.
     */
    public function list_bits(string $resourceid, string $offset, int $limit): array;

    /**
     * The blocks with these ids, as far as the brain still holds them.
     *
     * @param string[] $bitids
     * @return array<int, array<string, mixed>> The blocks ({@see http_client::block_item()}).
     */
    public function find_bits(array $bitids): array;

    /**
     * Change the title and text of one block. The brain files the block
     * anew: it comes back with a new id.
     *
     * @param string $bitid The block.
     * @param string $title Its new title (may be empty).
     * @param string $text Its new text.
     * @return array<string, mixed> The block as it is now ({@see http_client::block_item()}).
     */
    public function edit_bit(string $bitid, string $title, string $text): array;

    /**
     * Delete one block of a resource. The brain keeps a resource's last
     * block: removing the resource removes that one.
     *
     * @param string $bitid The block.
     * @param string $resourceid The resource it belongs to.
     * @return bool Whether the brain confirmed the deletion.
     */
    public function delete_bit(string $bitid, string $resourceid): bool;
}
