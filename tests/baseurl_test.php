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
 * Tests for which Report LMS address this plugin talks to.
 *
 * @package    local_reportlms
 * @copyright  2026 Luuk Verhoeven, ldesignmedia.nl <info@ldesignmedia.nl>
 * @author     Hamza Tamyachte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_reportlms;

use local_reportlms\admin\setting_baseurl;
use local_reportlms\local\api_client;
use local_reportlms\local\config;
use local_reportlms\local\launch;

/**
 * Keys and learner data only ever go to an https address.
 *
 * @covers \local_reportlms\admin\setting_baseurl
 * @covers \local_reportlms\local\api_client
 * @covers \local_reportlms\local\config
 * @covers \local_reportlms\local\launch
 */
final class baseurl_test extends \advanced_testcase {
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        require_once($CFG->libdir . '/adminlib.php');

        set_config('salt', 'salt-for-unit-tests', 'local_reportlms');
        set_config('environmentid', 'env_test0001', 'local_reportlms');
        set_config('launchsecret', 'launch-secret-for-unit-tests', 'local_reportlms');
    }

    /**
     * Addresses that may not be used.
     *
     * @return array<string, array{0: string}>
     */
    public static function refused_addresses(): array {
        return [
            'http' => ['http://reportlms.example.com'],
            'http in capitals' => ['HTTP://reportlms.example.com'],
            'no scheme' => ['reportlms.example.com'],
            'another scheme' => ['ftp://reportlms.example.com'],
            'no host' => ['https:///path'],
            'user name and password' => ['https://user:secret@reportlms.example.com'],
            'query' => ['https://reportlms.example.com?x=1'],
            'fragment' => ['https://reportlms.example.com#x'],
        ];
    }

    /**
     * The setting refuses it and keeps what was there.
     *
     * @dataProvider refused_addresses
     * @param string $url
     */
    public function test_the_setting_refuses_it(string $url): void {
        set_config('baseurl', 'https://reportlms.example.com', 'local_reportlms');

        $this->assertNotSame('', $this->setting()->write_setting($url));
        $this->assertSame('https://reportlms.example.com', get_config('local_reportlms', 'baseurl'));
    }

    /**
     * A value already stored is refused on every call, before anything is sent.
     *
     * @dataProvider refused_addresses
     * @param string $url
     */
    public function test_nothing_is_sent_to_it(string $url): void {
        set_config('baseurl', $url, 'local_reportlms');

        $calls = [
            'connect' => static fn(api_client $client) => $client->connect('https://lms.example.com', 'token'),
            'health' => static fn(api_client $client) => $client->health('key'),
            'push' => static fn(api_client $client) => $client->push('/api/v1/push/batch', '{}', 'key', 'secret', 'id'),
            'contact' => static fn(api_client $client) => $client->contact('key', 'secret', 'admin@example.com'),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call(new api_client(config::baseurl()));
                $this->fail($name . ' was sent to ' . $url);
            } catch (\moodle_exception $exception) {
                $this->assertSame('error:baseurlnotallowed', $exception->errorcode, $name);
            }
        }
    }

    /**
     * No launch token is made for it either.
     *
     * @dataProvider refused_addresses
     * @param string $url
     */
    public function test_no_launch_token_goes_to_it(string $url): void {
        set_config('baseurl', $url, 'local_reportlms');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error:baseurlnotallowed', 'local_reportlms'));

        launch::embed_url();
    }

    /**
     * An https address, with or without a port or a path, and an empty one both save.
     */
    public function test_https_is_accepted(): void {
        foreach (['https://reportlms.example.com', 'https://reportlms.example.com:8443/app', ''] as $url) {
            $this->assertSame('', $this->setting()->write_setting($url));
            $this->assertTrue(config::is_allowed_url(config::baseurl()));
        }

        $this->assertStringStartsWith(config::DEFAULT_BASEURL . '/embed?', launch::embed_url());
    }

    /**
     * Http works on a development site that says so in config.php.
     */
    public function test_http_needs_the_flag_in_config_php(): void {
        global $CFG;

        $CFG->local_reportlms_allowhttp = true;

        $this->assertSame('', $this->setting()->write_setting('http://localhost:8010'));
        $this->assertStringStartsWith('http://localhost:8010/embed?', launch::embed_url());
    }

    /**
     * The setting as settings.php builds it.
     *
     * @return setting_baseurl
     */
    private function setting(): setting_baseurl {
        return new setting_baseurl('local_reportlms/baseurl', '', '', config::DEFAULT_BASEURL, PARAM_URL);
    }
}
