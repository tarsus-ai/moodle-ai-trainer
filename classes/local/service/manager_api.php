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

use mod_tarsuscoach\local\client\client_factory;
use mod_tarsuscoach\local\client\client_interface;
use mod_tarsuscoach\local\client\configuration_exception;
use mod_tarsuscoach\local\client\transport_exception;
use mod_tarsuscoach\local\guardrail\blocked_exception;
use mod_tarsuscoach\local\guardrail\pipeline;
use mod_tarsuscoach\local\index\inclusions;
use mod_tarsuscoach\local\index\indexer;
use mod_tarsuscoach\local\index\reconciler;
use mod_tarsuscoach\local\index\repository;
use mod_tarsuscoach\local\index\status;
use mod_tarsuscoach\local\index\status_sync;
use mod_tarsuscoach\local\material\resolver;
use mod_tarsuscoach\local\material\resource_id;
use mod_tarsuscoach\local\output\presenter;
use mod_tarsuscoach\local\support\platform;

/**
 * The teacher's side: per-resource index actions, the inclusion switch and
 * the page sync, all for the course a Tarsus object lives in.
 *
 * Every resource id that arrives from the browser is checked to belong to
 * this object's course and to point at material the teacher can read -
 * isolation by id on the shared brain.
 *
 * @package    mod_tarsuscoach
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class manager_api
{
    /** @var string[] */
    public const ACTIONS = ['index', 'reindex', 'remove', 'retry'];

    /** Blocks per page of the knowledge blocks panel. */
    public const BITS_PAGE = 50;

    /** The longest title of a block, in characters. */
    public const BIT_TITLE_MAX = 1000;

    /** The longest text of a block, in characters (the brain keeps at most 5000 words). */
    public const BIT_TEXT_MAX = 50000;

    /** @var int The Tarsus activity. */
    private int $objid;
    /** @var int The course the activity lives in. */
    private int $containerref;
    /** @var repository The local index map: what the brain holds of the material. */
    private repository $repo;
    /** @var resolver Finds the course's material and turns it into bits for the brain. */
    private resolver $resolver;

    /**
     * Set up the material actions for one activity and its course.
     *
     * @param int $objid The Tarsus activity.
     * @param int $containerref The course the activity lives in.
     */
    public function __construct(int $objid, int $containerref) {
        $this->objid = $objid;
        $this->containerref = $containerref;
        $this->repo = new repository();
        $this->resolver = new resolver();
    }

    /**
     * Whether a resource id from the browser may be acted on here.
     *
     * @param string $resourceid The resource id.
     */
    private function allowed(string $resourceid): bool {
        $parts = resource_id::parse($resourceid);
        if ($parts === null || !resource_id::is_local($resourceid) || $parts['containerref'] !== $this->containerref) {
            return false;
        }
        $row = $this->repo->get($resourceid);
        if ($row !== null && !platform::cm_alive($parts['refid'])) {
            // Material that is gone may still be withdrawn.
            return true;
        }
        return $this->resolver->in_scope($parts['refid'], $this->containerref)
            && platform::cm_visible_to_user($parts['refid'], $this->containerref);
    }

    /**
     * One resource as the materials list shows it: its index status, the
     * actions it allows and whether this activity includes it.
     *
     * @param string $resourceid The resource.
     * @return array<string, mixed>
     */
    private function present(string $resourceid): array {
        $row = $this->repo->get($resourceid);
        $status = $row->status ?? status::NOT_INDEXED;
        return presenter::present($resourceid, $status, (int) ($row->timemodified ?? 0))
            + ['included' => in_array($resourceid, inclusions::for_object($this->objid), true)];
    }

    /**
     * Apply one action to one resource, synchronously.
     *
     * @param string $resourceid The resource id.
     * @param string $action The action: index, reindex, remove or retry.
     * @return array<string, mixed> {ok, error?, row}
     */
    public function action(string $resourceid, string $action): array {
        if (!in_array($action, self::ACTIONS, true) || !$this->allowed($resourceid)) {
            return ['ok' => false, 'error' => platform::txt('invalid_resource')];
        }

        $indexer = new indexer($this->resolver, $this->repo);
        switch ($action) {
            case 'index':
                $marked = $indexer->index_resource($resourceid);
                break;
            case 'reindex':
                $marked = $indexer->reindex_resource($resourceid);
                break;
            case 'remove':
                $marked = $indexer->remove_resource($resourceid);
                break;
            default:
                $marked = $indexer->retry_resource($resourceid);
                break;
        }
        if (!$marked) {
            return ['ok' => false, 'error' => platform::txt('action_failed'), 'row' => $this->present($resourceid)];
        }

        // The whole action runs in this request: allow a slow file upload
        // to finish (the client caps uploads at 300 seconds).
        if (function_exists('set_time_limit')) {
            @set_time_limit(330);
        }
        $error = '';
        try {
            $indexer->execute_now($resourceid);
        } catch (blocked_exception $e) {
            $error = platform::txt('guardrail_blocked_' . $e->reason);
        } catch (transport_exception $e) {
            platform::log($e->getMessage());
            $error = platform::txt('transport_error');
        } catch (configuration_exception $e) {
            $error = platform::txt($e->langkey);
        }

        return ['ok' => $error === '', 'error' => $error, 'row' => $this->present($resourceid)];
    }

    /**
     * Include or exclude a resource from this object's scope.
     *
     * @param string $resourceid The resource id.
     * @param bool $included True to include, false to exclude.
     * @return array<string, mixed>
     */
    public function set_included(string $resourceid, bool $included): array {
        if (!$this->allowed($resourceid)) {
            return ['ok' => false, 'error' => platform::txt('invalid_resource')];
        }
        if ($included) {
            // Only content the brain holds may be put in scope.
            $row = $this->repo->get($resourceid);
            if ($row === null || $row->status !== status::INDEXED) {
                return ['ok' => false, 'error' => platform::txt('include_not_indexed'), 'row' => $this->present($resourceid)];
            }
            inclusions::include($this->objid, $resourceid);
        } else {
            inclusions::exclude($this->objid, $resourceid);
        }
        return ['ok' => true, 'error' => '', 'row' => $this->present($resourceid)];
    }

    /**
     * Reconcile one page of the list against the brain in a single call,
     * then finish deletions that could not be delivered earlier.
     *
     * @param string[] $resourceids
     * @return array<string, mixed>
     */
    public function sync(array $resourceids): array {
        $resourceids = array_values(array_unique(array_map('strval', $resourceids)));
        if (count($resourceids) > client_interface::BATCH_LIMIT) {
            return ['ok' => false, 'error' => platform::txt('too_many_resources', ['max' => client_interface::BATCH_LIMIT])];
        }
        foreach ($resourceids as $resourceid) {
            if (!$this->allowed($resourceid)) {
                return ['ok' => false, 'error' => platform::txt('invalid_resource')];
            }
        }

        $error = '';
        try {
            (new status_sync($this->repo))->refresh($resourceids);
        } catch (blocked_exception $e) {
            $error = platform::txt('guardrail_blocked_' . $e->reason);
        } catch (transport_exception $e) {
            platform::log($e->getMessage());
            $error = platform::txt('transport_error');
        } catch (configuration_exception $e) {
            $error = platform::txt($e->langkey);
        }

        // Deliveries that failed when content left the course have nowhere
        // else to be retried from; this is the moment to finish them.
        (new reconciler($this->repo, $this->resolver))->sweep();

        $rows = [];
        foreach ($resourceids as $resourceid) {
            $rows[] = $this->present($resourceid);
        }
        return ['ok' => $error === '', 'error' => $error, 'rows' => $rows];
    }

    /**
     * One page of the blocks the brain made from a resource, for the
     * knowledge blocks panel.
     *
     * @param string $resourceid The resource.
     * @param string $offset Where the page starts: '' for the first page.
     * @return array<string, mixed> {ok, error, bits, offset, changed}; offset '' after the last page,
     *     changed when the material changed in the course and is about to be indexed again.
     */
    public function bits(string $resourceid, string $offset): array {
        $refusal = $this->bits_refusal($resourceid);
        if ($refusal !== null) {
            return $refusal;
        }
        $changed = ($this->repo->get($resourceid)->status ?? '') === status::PENDING_REINDEX;
        return $this->guarded(function () use ($resourceid, $offset, $changed): array {
            $page = (new pipeline())->execute(
                fn() => client_factory::get_client()->list_bits($resourceid, $offset, self::BITS_PAGE)
            );
            return [
                'ok' => true,
                'error' => '',
                'bits' => array_map(static fn(array $bit): array => self::block($bit), $page['bits']),
                'offset' => (string) $page['offset'],
                'changed' => $changed,
            ];
        });
    }

    /**
     * Change the title and text of one block of a resource. The brain
     * files the block anew: the reply carries it with its new id.
     *
     * @param string $resourceid The resource.
     * @param string $bitid The block.
     * @param string $title Its new title (may be empty).
     * @param string $text Its new text.
     * @return array<string, mixed> {ok, error, bit} or, when the block is gone, {ok: false, gone: true, error}.
     */
    public function edit_bit(string $resourceid, string $bitid, string $title, string $text): array {
        $refusal = $this->bits_refusal($resourceid);
        if ($refusal !== null) {
            return $refusal;
        }
        $title = trim($title);
        $text = trim($text);
        if ($text === '') {
            return ['ok' => false, 'error' => platform::txt('bit_text_required')];
        }
        if (\core_text::strlen($title) > self::BIT_TITLE_MAX || \core_text::strlen($text) > self::BIT_TEXT_MAX) {
            return ['ok' => false, 'error' => platform::txt('bit_too_long')];
        }
        return $this->guarded(function () use ($resourceid, $bitid, $title, $text): array {
            if (!$this->holds_bit($resourceid, $bitid)) {
                return $this->gone();
            }
            try {
                $bit = (new pipeline())->execute(fn() => client_factory::get_client()->edit_bit($bitid, $title, $text));
            } catch (transport_exception $e) {
                if ($e->says('NO LONGER AVAILABLE')) {
                    return $this->gone();
                }
                throw $e;
            }
            return ['ok' => true, 'error' => '', 'bit' => self::block($bit)];
        });
    }

    /**
     * Delete one block of a resource. The brain keeps a resource's last
     * block: the teacher removes the resource instead.
     *
     * @param string $resourceid The resource.
     * @param string $bitid The block.
     * @return array<string, mixed> {ok, error}; when the block is gone also gone: true, for the last block last: true.
     */
    public function delete_bit(string $resourceid, string $bitid): array {
        $refusal = $this->bits_refusal($resourceid);
        if ($refusal !== null) {
            return $refusal;
        }
        return $this->guarded(function () use ($resourceid, $bitid): array {
            if (!$this->holds_bit($resourceid, $bitid)) {
                return $this->gone();
            }
            try {
                $deleted = (new pipeline())->execute(fn() => client_factory::get_client()->delete_bit($bitid, $resourceid));
            } catch (transport_exception $e) {
                if ($e->says('AT LEAST ONE BIT')) {
                    return ['ok' => false, 'last' => true, 'error' => platform::txt('bit_last')];
                }
                if ($e->says('NO LONGER AVAILABLE')) {
                    return $this->gone();
                }
                throw $e;
            }
            return $deleted ? ['ok' => true, 'error' => ''] : ['ok' => false, 'error' => platform::txt('action_failed')];
        });
    }

    /**
     * Why the blocks of a resource cannot be shown or changed here: the
     * resource is not this course's, or the brain does not hold it. Null
     * when they can.
     *
     * @param string $resourceid The resource.
     * @return array<string, mixed>|null
     */
    private function bits_refusal(string $resourceid): ?array {
        if (!$this->allowed($resourceid)) {
            return ['ok' => false, 'error' => platform::txt('invalid_resource')];
        }
        $row = $this->repo->get($resourceid);
        $status = $row->status ?? status::NOT_INDEXED;
        if (!presenter::has_bits($status)) {
            return ['ok' => false, 'error' => platform::txt('bits_not_indexed'), 'row' => $this->present($resourceid)];
        }
        return null;
    }

    /**
     * Whether the brain holds the block and it belongs to the resource.
     * A block id comes from the browser: a block of another course's
     * material is never changed from here.
     *
     * @param string $resourceid The resource.
     * @param string $bitid The block.
     * @return bool
     */
    private function holds_bit(string $resourceid, string $bitid): bool {
        if (trim($bitid) === '') {
            return false;
        }
        $found = (new pipeline())->execute(fn() => client_factory::get_client()->find_bits([$bitid]));
        foreach ($found as $bit) {
            if ($bit['id'] === $bitid && $bit['sourceid'] === $resourceid) {
                return true;
            }
        }
        return false;
    }

    /**
     * The reply when a block no longer exists, for example because the
     * material was indexed again: the browser loads the list anew.
     *
     * @return array<string, mixed>
     */
    private function gone(): array {
        return ['ok' => false, 'gone' => true, 'error' => platform::txt('bit_gone')];
    }

    /**
     * Run a call to the brain for the knowledge blocks panel; a refusal
     * of the guardrails, an unreachable brain or a missing setting is
     * answered with its message.
     *
     * @param callable $work Returns the reply.
     * @return array<string, mixed>
     */
    private function guarded(callable $work): array {
        try {
            return $work();
        } catch (blocked_exception $e) {
            return ['ok' => false, 'error' => platform::txt('guardrail_blocked_' . $e->reason)];
        } catch (transport_exception $e) {
            platform::log($e->getMessage());
            return ['ok' => false, 'error' => platform::txt('transport_error')];
        } catch (configuration_exception $e) {
            return ['ok' => false, 'error' => platform::txt($e->langkey)];
        }
    }

    /**
     * A block as the browser gets it: what the panel shows, without the
     * resource it belongs to.
     *
     * @param array $bit The block from the client.
     * @return array<string, mixed>
     */
    private static function block(array $bit): array {
        return [
            'id' => (string) ($bit['id'] ?? ''),
            'type' => (string) ($bit['type'] ?? 'text'),
            'title' => (string) ($bit['title'] ?? ''),
            'text' => (string) ($bit['text'] ?? ''),
            'image' => (string) ($bit['image'] ?? ''),
            'edited' => !empty($bit['edited']),
        ];
    }
}
