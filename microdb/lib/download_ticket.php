<?php
/**
 * File: download_ticket.php
 * Description: Short-lived tickets for downloading one StraboMicro project.
 *
 *              The StraboMicro apps fetch a project file without signing in,
 *              from an address the server gave them a moment earlier. That
 *              address used to hold the project's number, so anyone could
 *              fetch any project by counting (2026-12-31). Now the server hands
 *              out a random ticket after it has checked who is asking, and
 *              download_micro_file.php wants a ticket, a public project, or a
 *              signed-in person who may see the project.
 *
 *              Two shapes: 't' + 40 hex digits; and 12 digits for the
 *              strabomicro://open?p= link of the web viewer, because released
 *              apps accept digits only there (project numbers are far shorter).
 *              The table (sql/one_time_links.sql) keeps SHA-256 values only.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

require_once __DIR__ . '/sync_guard.php';

const MICRO_TICKET_SECONDS = 21600;        // 6 hours
const MICRO_TICKET_LINK_SECONDS = 43200;   // 12 hours: a viewer page can stay open a while

/** A new ticket for project number $projectId, or null when it cannot be stored. */
function micro_ticket_make($db, $projectId, $userpkey, $digitsOnly = false) {
	$ticket = $digitsOnly ? (string)random_int(100000000000, 999999999999) : 't' . bin2hex(random_bytes(20));
	$db->prepare_query("DELETE FROM micro_download_tickets WHERE expires_at < now()", array());
	$stored = $db->get_var_prepared(
		"WITH i AS (INSERT INTO micro_download_tickets (ticket_hash, project_id, user_pkey, expires_at)
		 VALUES ($1, $2, $3, now() + $4 * interval '1 second') RETURNING project_id) SELECT project_id FROM i",
		array(hash('sha256', $ticket), (int)$projectId, (int)$userpkey, $digitsOnly ? MICRO_TICKET_LINK_SECONDS : MICRO_TICKET_SECONDS)
	);
	return (int)$stored === (int)$projectId ? $ticket : null;
}

/** Does this look like a ticket (and not like a project number)? */
function micro_ticket_shape($value) {
	return is_string($value) && preg_match('/^(t[0-9a-f]{40}|[0-9]{12})$/D', $value) === 1;
}

/** The project number a ticket stands for, or null (unknown, or run out). */
function micro_ticket_project($db, $ticket) {
	if (!micro_ticket_shape($ticket)) return null;
	$id = $db->get_var_prepared("SELECT project_id FROM micro_download_tickets WHERE ticket_hash = $1 AND expires_at > now()", array(hash('sha256', $ticket)));
	return ($id === null || $id === '') ? null : (int)$id;
}

/** The address an app downloads the project from. */
function micro_ticket_url($db, $projectId, $userpkey) {
	return '/straboMicroFiles/' . micro_ticket_make($db, $projectId, $userpkey) . '/project.zip';
}

/** Project number for a ticket, or for a plain number this person may see; else null. */
function micro_ticket_or_readable($db, $value, $userpkey) {
	$value = (string)$value;
	if (micro_ticket_shape($value)) return micro_ticket_project($db, $value);
	if (preg_match('/^[0-9]{1,9}$/D', $value) !== 1) return null;
	$id = $db->get_var_prepared("SELECT id FROM micro_projectmetadata WHERE id = $1 AND " . micro_sync_readable_sql(), array((int)$value, (int)$userpkey));
	return ($id === null || $id === '') ? null : (int)$id;
}
