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

use core_external\external_function_parameters;
use core_external\external_value;
use mod_tarsuscoach\local\page\coach;

/**
 * Change the title and text of one knowledge block of a piece of material.
 *
 * @package    mod_tarsuscoach
 * @copyright  2026 Tarsus GmbH
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class edit_material_bit extends base {
    /**
     * The parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module of the activity'),
            'resourceid' => new external_value(PARAM_RAW, 'The material'),
            'bitid' => new external_value(PARAM_RAW, 'The block'),
            'title' => new external_value(PARAM_RAW, 'The new title, may be empty'),
            'text' => new external_value(PARAM_RAW, 'The new text'),
        ]);
    }

    /**
     * Change the title and text of one knowledge block of a piece of material.
     *
     * @param int $cmid The course module of the activity.
     * @param string $resourceid The material.
     * @param string $bitid The block.
     * @param string $title The new title, may be empty.
     * @param string $text The new text.
     * @return array The reply, JSON encoded.
     */
    public static function execute(int $cmid, string $resourceid, string $bitid, string $title, string $text): array {
        [
            'cmid' => $cmid,
            'resourceid' => $resourceid,
            'bitid' => $bitid,
            'title' => $title,
            'text' => $text,
        ] = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'resourceid' => $resourceid,
            'bitid' => $bitid,
            'title' => $title,
            'text' => $text,
        ]);
        [$tarsus, $settings] = self::activity($cmid, true);
        return self::respond(
            'edit block',
            static fn(): array => coach::manager_api($tarsus)->edit_bit($resourceid, $bitid, $title, $text)
        );
    }
}
