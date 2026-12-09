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
 * Version information for local_oerclient.
 *
 * @package    local_oerclient
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_oerclient';
// Bumped for this plugin's first db/services.php: external-function
// registrations are only re-read on upgrade, so without it the share-status
// poller is rejected on an already-installed site. The new AMD module's
// cache revision keys on this number too.
// 2026102001 is the 1.0.8 release (the post-import checklist fix, readable
// badges, the plugin icon). No schema, services or capability change.
// 2026102900: local/oerclient:import gains RISK_XSS (capabilities are
// re-read only on upgrade), and the upgrade step that splits
// 'allowprivateexchange' off 'acceptinvalidcerts'. Release unchanged.
// 2026120500 is the 1.0.11 release (issue #5 and the 5.3 import rollback).
// No schema, services or capability change.
// 2026121000 is the 1.0.12 release (issue #6). No schema, services or
// capability change.
$plugin->version   = 2026121000;
// 2025041400 = the Moodle 5.0 branching version. The previous value
// (2024100700) was Moodle 4.5 while its comment claimed 5.0 — and this
// plugin hard-depends on core\navigation\navigation_node, which only exists
// under that namespace since 5.0 (MDL-82159), so a 4.5 install would fatal
// on every course page for a sharer.
$plugin->requires  = 2025041400;
$plugin->supported = [500, 503];
$plugin->release   = '1.0.12';
$plugin->maturity  = MATURITY_STABLE;
