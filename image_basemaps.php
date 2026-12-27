<?php
/**
 * File: image_basemaps.php
 * Description: Handles basemap image retrieval and display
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

?>

			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Image Basemaps</h2>
						</header>
							<section id="content">

<?php

require_once("includes/dataset_files.php");
$files = DatasetFiles::open($strabo, $neodb, $_GET);
$image_basemaps = $files ? $files->basemaps() : array();

if(count($image_basemaps) == 0){

?>

	No image basemaps found here.

							</section>

					<div class="bottomSpacer"></div>

					</div>
				</div>

<?php

	include 'includes/mfooter.php';
	exit();
}

?>
<div style="padding-bottom:5px;padding-left:3px;">
	<a href="zip_basemaps?<?php echo htmlspecialchars($files->query())?>">Download All</a>
</div>
<table>
<?php

foreach($image_basemaps as $n => $b){
	$link = 'i=' . $b['id'] . '&amp;dataset_id=' . $b['dataset_id'] . '&amp;owner=' . $files->owner;
	echo DatasetFiles::heading($image_basemaps, $n, 4);
	?>
	<tr>
		<td><a href="image_basemap?<?php echo $link?>"><img src="/dbimages/<?php echo htmlspecialchars($b['filename'])?>" width="100" loading="lazy" alt=""></a></td>
		<td style="padding-left:20px;"><?php echo htmlspecialchars($b['name'])?></td>
		<td style="padding-left:20px;"><a href="image_basemap?<?php echo $link?>">View</a></td>
		<td style="padding-left:20px;"><a href="download_basemap?<?php echo $link?>">Download</a></td>
	</tr>
	<?php
}
?>
</table>

							</section>

					<div class="bottomSpacer"></div>

					</div>
				</div>

<?php

include 'includes/mfooter.php';
?>