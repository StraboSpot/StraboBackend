<?php
/**
 * File: dataset_strat_sections.php
 * Description: Displays stratigraphic sections for datasets
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2025 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");

include("prepare_connections.php");

$credentials = $_SESSION['credentials'];

include 'includes/mheader.php';

require_once("includes/dataset_files.php");
$files = DatasetFiles::open($strabo, $neodb, $_GET);
$sections = $files ? $files->sections() : array();

?>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Strat Sections:</h2>
						</header>
							<section id="content">

<?php

if($sections){
	?>

			<div class="strabotable" style="margin-left:0px;">

			<table>

			<tr>
				<td style="width:100px;">Download</td>
				<td>Strat Section</td>
			</tr>
	<?php
	foreach($sections as $n => $section){
		$link = 'id=' . $section['id'] . '&amp;did=' . $section['dataset_id'] . '&amp;owner=' . $files->owner;
		echo DatasetFiles::heading($sections, $n, 2);
	?>
			<tr>
				<td nowrap>
					<div align="center">
						<a href="strat_section?<?php echo $link?>" target="_blank">SVG</a>
						&nbsp;&nbsp;&nbsp;
						<a href="strat_section_csv?<?php echo $link?>" target="_blank">CSV</a>
					</div>
				</td>
				<td><?php echo htmlspecialchars($section['name'])?></td>
			</tr>
	<?php
	}
	?>
			</table>

			</div>

	<?php
}else{
	?>
	Sorry. No Strat Section data exists here.
	<?php
}

?>
							</section>

					<div class="bottomSpacer"></div>

					</div>
				</div>
<?php

include 'includes/mfooter.php';
?>