<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_exammanager\output;

use renderer_base;

/**
 * Helpers shared by the pages to prepare the data of the templates.
 *
 * @package    local_exammanager
 * @copyright  2026 KAMA <ousmane.kama@unchk.edu.sn>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class template_helper {
    /**
     * Converts a value => label list to the options of a select element.
     *
     * @param array $choices Labels, by value.
     * @param string $selected Selected value.
     * @return array
     */
    public static function options(array $choices, string $selected): array {
        $options = [];
        foreach ($choices as $value => $label) {
            $options[] = [
                'value' => (string)$value,
                'label' => (string)$label,
                'selected' => (string)$value === $selected,
            ];
        }

        return $options;
    }

    /**
     * Renders notifications with the core renderer.
     *
     * @param renderer_base $output Renderer.
     * @param array $notifications List of [message, type].
     * @return string
     */
    public static function notifications(renderer_base $output, array $notifications): string {
        $html = '';
        foreach ($notifications as [$message, $type]) {
            $html .= $output->render(new \core\output\notification($message, $type));
        }

        return $html;
    }
}
