<?php
/**
 * File: field_project_link.php
 * Description: The landing page link of a StraboField project, to copy into
 *              letters and publications (My Field Data > project options >
 *              Get Landing Page Link). ?p=<project id>&owner=<user pkey>, for
 *              the project's owner and collaborators. The short link sits in
 *              landing_pages beside the datasets' links, as
 *              "project:<project id>:<owner>"; land.php follows it. A project
 *              keeps one link for good.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
require_once("StraboFieldProjectDetail/lib/FieldProject.php");

$viewer = (int)$_SESSION['userpkey'];
$pid = is_string($_GET['p'] ?? null) ? $_GET['p'] : '';
$owner = is_string($_GET['owner'] ?? null) && ctype_digit($_GET['owner']) ? (int)$_GET['owner'] : $viewer;

$level = ctype_digit($pid) ? ExportAccess::level($db, $viewer, $pid, $owner) : null;
$project = in_array($level, array(ExportAccess::OWNER, ExportAccess::COLLABORATOR), true)
	? FieldProject::load($neodb, $pid, $owner) : null;

$link = '';
if($project){
	$key = "project:$pid:$owner";
	$find = function() use ($db, $key){ return (string)$db->get_var_prepared("SELECT hash FROM landing_pages WHERE datasetid = $1", array($key)); };
	$hash = $find();
	for($try = 0; $hash === '' && $try < 20; $try++){
		$new = '';
		for($i = 0; $i < 6; $i++) $new .= '23456789abcdefghjkmnpqrstuvwxyz'[random_int(0, 30)];
		// Nothing is added when the code is taken, or when another request made this project's link meanwhile.
		$db->prepare_query("INSERT INTO landing_pages (hash, datasetid) VALUES ($1, $2) ON CONFLICT DO NOTHING", array($new, $key));
		$hash = $find();
	}
	if($hash !== '') $link = "https://strabospot.org/d/$hash";
	$page = '/fpl/' . $pid . '?owner=' . $owner;
}

include("includes/mheader.php");
?>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2>Project Landing Page</h2>
						</header>
<?php
if($link === ''){
?>
						<p style="text-align:center;">Project not found.</p>
<?php
}else{
?>
						<div style="max-width:560px;margin:0 auto;text-align:center;">
							<h3><?php echo htmlspecialchars($project['name'] ?: 'Untitled project')?></h3>
							<p>Use this link in letters and publications:</p>
							<input id="copybox" type="text" value="<?php echo $link?>" readonly aria-label="Landing page link" onclick="this.select();" style="text-align:center;">
							<ul class="actions special" style="margin-top:20px;">
								<li><a class="button primary" role="button" href="#" id="copylink" data-clipboard-text="<?php echo $link?>">Copy Link</a></li>
								<li><a class="button" href="<?php echo htmlspecialchars($page)?>" target="_blank">View Project Page</a></li>
							</ul>
<?php if(!$project['is_public']){ ?>
							<p id="privatenote"><strong>This project is private.</strong> For now the link opens only for the project's owner and collaborators, after signing in. Once the project is set to public, the same link opens for everyone.</p>
<?php } ?>
						</div>
						<script>
							document.getElementById('copylink').addEventListener('click', function(e){ e.preventDefault(); });
							new ClipboardJS('#copylink').on('success', function(e){
								e.clearSelection();
								e.trigger.textContent = 'Copied';
								setTimeout(function(){ e.trigger.textContent = 'Copy Link'; }, 2000);
							});
						</script>
<?php
}
?>
					<div class="bottomSpacer"></div>

					</div>
				</div>
<?php
include("includes/mfooter.php");
?>
