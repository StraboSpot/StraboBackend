<?php
/**
 * File: field_copy_status.php
 * Description: Progress of one project copy as JSON, for field_copy.php
 *              (?job=field_copy pkey). Answers only for the account that
 *              asked for the copy.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */
include("logincheck.php");
include("prepare_connections.php");
session_write_close();
require_once("includes/fieldcopy/FieldCopyJob.php");

header('Content-Type: application/json');
header('Cache-Control: no-store');

$row = FieldCopyJob::tableReady($db) ? FieldCopyJob::get($db, (int)($_GET['job'] ?? 0), $userpkey) : null;
if (!$row) { echo json_encode(array('found' => false)); exit(); }
echo json_encode(FieldCopyJob::view($row));
