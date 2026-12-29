<?php
/**
 * File: delete_project.php
 * Description: Deletes projects and all associated data from the system
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");

include("prepare_connections.php");

$id = $_GET['id'];

// In a research group other people work in it: it has to leave the group first
require_once(__DIR__ . '/researchgroups/lib/RgField.php');
if(RgField::groupOf($db, $userpkey, (int)$id) !== null){
	header("Location: /collaborate?p=" . (int)$id);
	exit();
}

$strabo->deleteProject($id);

header("Location:my_field_data");
?>