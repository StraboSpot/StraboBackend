<?php
/**
 * File: move_dataset.php
 * Description: The old address of "Move To" on My StraboField Data. Moving a dataset to another
 *              project is now /field_move (field_move.php), which asks for the project and brings
 *              the search index, the mirror and the sample links along. This address only sends
 *              an old link on to that page; it moves nothing.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");

$datasetid = (string)($_GET['did'] ?? '');
header('Location: ' . (preg_match('/^\d{1,18}$/', $datasetid) ? '/field_move?d=' . $datasetid : '/my_field_data'));
exit();
