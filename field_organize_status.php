<?php
/**
 * File: field_organize_status.php
 * Description: Progress of one change to a project's datasets as JSON, for field_organize.php
 *              (?job=field_organize pkey). Answers only for the account that
 *              asked for the change.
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
require_once("includes/fieldorganize/FieldOrganizeJob.php");

header('Content-Type: application/json');
header('Cache-Control: no-store');

$row = FieldOrganizeJob::tableReady($db) ? FieldOrganizeJob::get($db, (int)($_GET['job'] ?? 0), $userpkey) : null;
if (!$row) { echo json_encode(array('found' => false)); exit(); }
echo json_encode(FieldOrganizeJob::view($db, $row));
