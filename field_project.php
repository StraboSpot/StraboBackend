<?php
/**
 * File: field_project.php
 * Description: Field Project Wizard, one prepared project: the steps Basics,
 *              Study area, Maps, Offline maps, Rock units and Package. The
 *              Field Camp Wizard's page (field_camp.php) without the Accounts
 *              and Student work steps, for any user: this file only says which
 *              wizard was asked for. ?new=1 starts a project; ?id=N&step=...
 *              opens an existing one.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

$fcEntry = 'project';
include(__DIR__ . "/field_camp.php");
