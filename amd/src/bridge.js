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
 * The conversation between this page and the embedded dashboard.
 *
 * The dashboard renders on the Report LMS origin and holds only codes, because
 * codes are all this site ever sends it. It asks this page for the names, this
 * page asks Moodle, and the answer goes straight back into the frame. Nothing
 * fetched here is ever sent to Report LMS: names and contact details reach the
 * browser and stop there.
 *
 * This code ships with the plugin and nothing on this page is loaded from the
 * Report LMS server. A script served from there would run in this page with the
 * viewer's session, so whoever controlled that server would control every
 * connected Moodle. A fix here therefore needs a plugin update, on purpose.
 *
 * Two rules hold for every message. It has to come from the frame on this page
 * and from the configured origin, and every answer is sent to that origin,
 * never to '*'.
 *
 * @module     local_reportlms/bridge
 * @copyright  2026 Luuk Verhoeven, ldesignmedia.nl <info@ldesignmedia.nl>
 * @author     Hamza Tamyachte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

/**
 * Which build of this conversation is running, reported when the frame says hello.
 *
 * @type {string}
 */
const BRIDGE_VERSION = '2.0.0';

/**
 * The most codes the contact lookup answers in one call.
 *
 * @type {number}
 */
const CONTACT_BATCH = 1000;

/**
 * Call one of this plugin's web services as the logged-in viewer.
 *
 * @param {string} methodname
 * @param {Object} args
 * @returns {Promise}
 */
const call = (methodname, args) => Ajax.call([{methodname, args}])[0];

/**
 * Keep the codes that can be codes.
 *
 * @param {Array} codes
 * @returns {string[]}
 */
const strings = (codes) => codes.filter((code) => typeof code === 'string');

/**
 * Keep a field Moodle answered with, or null for one it answered without.
 *
 * @param {*} value
 * @returns {?string}
 */
const field = (value) => (typeof value === 'string' && value.trim() !== '' ? value.trim() : null);

/**
 * Drop the welcome flag from the address.
 *
 * It is spent the moment the frame is built with it, so a refresh should be a
 * refresh rather than a second connection being celebrated.
 */
const spendWelcomeFlag = () => {
    const here = new URL(window.location.href);

    if (here.searchParams.has('welcome')) {
        here.searchParams.delete('welcome');
        window.history.replaceState(null, '', here.toString());
    }
};

/**
 * What the departments, functions and other coded labels are called here.
 *
 * @param {string[]} codes
 * @returns {Promise<Object>}
 */
const resolveLabels = async(codes) => {
    const response = await call('local_reportlms_resolve_labels', {codes});

    return Object.fromEntries(response.labels.map((entry) => [
        entry.code,
        {label: entry.label, kind: entry.kind, parent: entry.parent ?? null},
    ]));
};

/**
 * The names of the people behind these codes, for those the viewer may see.
 *
 * @param {string[]} codes
 * @returns {Promise<Object>}
 */
const resolveNames = async(codes) => {
    const response = await call('local_reportlms_resolve_learners', {codes});

    return Object.fromEntries(response.learners.map((entry) => [entry.code, entry.name]));
};

/**
 * The contact details behind these codes, one batch after another.
 *
 * Moodle decides who may see them. One refusal ends the asking and nothing
 * gathered before it is handed over, because it is a decision about the viewer
 * and not about a code. A failed call hands over nothing either: a partial list
 * would look like a complete one. Never rejects.
 *
 * @param {string[]} codes
 * @returns {Promise<Object>} A status of ok, not_allowed or unsupported, and the contacts by code.
 */
const resolveContacts = async(codes) => {
    const contacts = {};

    try {
        for (let i = 0; i < codes.length; i += CONTACT_BATCH) {
            const response = await call('local_reportlms_resolve_learner_contacts', {
                codes: codes.slice(i, i + CONTACT_BATCH),
            });

            if (response.allowed !== true) {
                return {status: 'not_allowed', contacts: {}};
            }

            response.learners.forEach((entry) => {
                contacts[entry.code] = {email: field(entry.email), phone: field(entry.phone)};
            });
        }
    } catch (error) {
        return {status: 'unsupported', contacts: {}};
    }

    return {status: 'ok', contacts};
};

/**
 * Connect this site, as the administrator who pressed the button in the setup steps.
 *
 * @param {Object} message
 * @param {Function} answer
 */
const connect = async(message, answer) => {
    try {
        const result = await call(
            'local_reportlms_connect',
            typeof message.contact_email === 'string' ? {'contact_email': message.contact_email} : {}
        );

        if (!result.connected) {
            answer({type: 'reportlms:connect-failed', error: result.error});
            return;
        }

        // The dashboard replaces the steps, so there is nothing to tell the
        // frame. The flag is how the report knows to say hello.
        const next = new URL(window.location.href);
        next.searchParams.set('welcome', '1');
        window.location.replace(next.toString());
    } catch (error) {
        answer({type: 'reportlms:connect-failed', error: String(error?.message || error?.errorcode || error)});
    }
};

/**
 * Listen to the frame, and to nothing else.
 *
 * @param {string} origin Report LMS origin, scheme and host only.
 * @param {string} frameselector
 * @param {Object} ready What to answer when the frame asks whether anybody is here.
 * @param {Object} handlers What this page does, by message type. Any other message is ignored.
 */
const listen = (origin, frameselector, ready, handlers) => {
    const frame = document.querySelector(frameselector);

    if (origin === '' || frame === null) {
        return;
    }

    spendWelcomeFlag();

    window.addEventListener('message', (event) => {
        const message = event.data;

        if (event.origin !== origin || event.source !== frame.contentWindow || !message || typeof message !== 'object') {
            return;
        }

        const answer = (data) => event.source.postMessage(data, origin);

        if (message.type === 'reportlms:hello') {
            answer({type: 'reportlms:ready', bridgeVersion: BRIDGE_VERSION, bridge: 'plugin', ...ready});
        } else if (Object.prototype.hasOwnProperty.call(handlers, message.type)) {
            handlers[message.type](message, answer);
        }
    });
};

/**
 * Answer the embedded dashboard: names, labels and contact details behind the codes it draws.
 *
 * @param {string} origin Report LMS origin, scheme and host only.
 * @param {string} frameselector
 * @param {number} pluginversion This plugin's version, so the frame can say which one is running.
 */
export const init = (origin, frameselector, pluginversion) => {
    // A lookup that fails is answered with nothing rather than not at all: the
    // frame is waiting, and a list of codes is worth more than one that never
    // finishes loading.
    const lookup = (type, key, resolve) => async(message, answer) => {
        if (!Array.isArray(message.codes)) {
            return;
        }

        const found = await resolve(strings(message.codes)).catch(() => ({}));
        answer({type, requestId: message.requestId, [key]: found});
    };

    listen(origin, frameselector, {pluginVersion: pluginversion}, {
        'reportlms:resolve': lookup('reportlms:labels', 'labels', resolveLabels),
        'reportlms:learners': lookup('reportlms:learner-names', 'names', resolveNames),
        'reportlms:contacts': async(message, answer) => {
            if (Array.isArray(message.codes)) {
                const found = await resolveContacts(strings(message.codes));
                answer({type: 'reportlms:learner-contacts', requestId: message.requestId, ...found});
            }
        },
    });
};

/**
 * Answer the setup steps, the only frame that may ask to connect this site.
 *
 * @param {string} origin Report LMS origin, scheme and host only.
 * @param {string} frameselector
 * @param {number} pluginversion This plugin's version, so the frame can say which one is running.
 * @param {string} adminemail The viewer's e-mail address when they may connect the site, to prefill the contact
 *                            field. Empty otherwise.
 */
export const initSetup = (origin, frameselector, pluginversion, adminemail) => {
    listen(origin, frameselector, {pluginVersion: pluginversion, 'admin_email': adminemail}, {
        'reportlms:connect': connect,
        // Setup finished while somebody was watching the steps. Reload, and
        // the dashboard is simply there.
        'reportlms:connected': () => window.location.reload(),
    });
};
