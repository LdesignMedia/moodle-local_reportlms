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

/**
 * The Report LMS address setting.
 *
 * @package    local_reportlms
 * @copyright  2026 Luuk Verhoeven, ldesignmedia.nl <info@ldesignmedia.nl>
 * @author     Hamza Tamyachte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_reportlms\admin;

use local_reportlms\local\config;

/**
 * Takes only an address this plugin may send keys and learner data to.
 */
class setting_baseurl extends \admin_setting_configtext {
    /**
     * Check the address on save.
     *
     * Empty is fine: it means the default address.
     *
     * @param string $data
     *
     * @return string|bool True when it may be saved, otherwise the reason.
     */
    public function validate($data) {
        $valid = parent::validate($data);

        if ($valid !== true || trim($data) === '' || config::is_allowed_url(trim($data))) {
            return $valid;
        }

        return get_string('error:baseurlnotallowed', 'local_reportlms');
    }
}
