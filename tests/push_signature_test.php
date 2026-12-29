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

namespace local_reportlms;

use local_reportlms\local\api_client;
use local_reportlms\local\config;

/**
 * A signature is made for one call, and says so.
 *
 * @package    local_reportlms
 * @copyright  2026 Luuk Verhoeven, ldesignmedia.nl <info@ldesignmedia.nl>
 * @author     Hamza Tamyachte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_reportlms\local\api_client::signature
 */
final class push_signature_test extends \basic_testcase {
    public function test_the_signature_is_the_one_report_lms_checks(): void {
        // The same example stands in Report LMS's SignatureBoundToItsCallTest.
        $this->assertSame(
            'v2=12ec18a2d21f398b86e28d9b656b84be06af5b57aad4611bc5aaf61b2678906e',
            api_client::signature(1798545600, config::CONTACT_PATH, '{"contact_email":"a@example.org"}', 'secret')
        );
    }

    public function test_a_signature_for_one_call_differs_from_that_for_another(): void {
        $this->assertNotSame(
            api_client::signature(1798545600, config::CONTACT_PATH, '{}', 'secret'),
            api_client::signature(1798545600, config::DEFAULT_PUSHPATH, '{}', 'secret')
        );
    }
}
