<?php
/**
 * File: field_project_wizard.php
 * Description: Field Project Wizard, first page: the projects a user has
 *              prepared for StraboField on the website (study area, maps,
 *              offline map tiles, rock units as tags), with a button to start
 *              a new one. The Field Camp Wizard for one person: no accounts,
 *              and StraboField offers the project to the user's own account
 *              at sign-in. Open to every signed-in account except the
 *              dedicated camp accounts (FieldCamp::canUseProjects).
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
require_once __DIR__ . '/includes/fieldcamp/FieldCamp.php';
require_once __DIR__ . '/includes/fieldcamp/FieldCampUnits.php';
require_once __DIR__ . '/includes/fieldcamp/FieldCampPackage.php';
require_once __DIR__ . '/includes/fieldcamp/FieldCampTiles.php';

if(!FieldCamp::canUseProjects($db, $userpkey)){
	header("HTTP/1.0 404 Not Found");
	exit("Not found.");
}

$projects = FieldCamp::listProjects($db, $userpkey);
$full = count($projects) >= FieldCamp::MAX_PROJECTS;
$isAdmin = FieldCamp::isAdmin($userpkey);
// Deleted projects are kept on the server; the admin can bring one back for its owner.
// They stay off the page until the admin asks for them (?deleted=1).
$deletedProjects = $isAdmin ? FieldCamp::listDeletedProjects($db) : array();
$showDeleted = $deletedProjects && isset($_GET['deleted']);
$canDelete = FieldCamp::canDeleteCamps($db);

$flash = $_SESSION['fieldcamp_flash'] ?? null;
unset($_SESSION['fieldcamp_flash']);

// Label style per state (FieldCamp::stateOf).
$stateStyle = array('setup' => 'off', 'building' => 'building', 'ready' => 'ready', 'attention' => 'failed', 'closed' => 'off');

include("includes/mheader.php");
include("includes/fieldcamp/fieldcamp_style.php");
?>

<div id="main" class="wrapper style1">
	<div class="container">

		<header class="major">
			<h2>Field Project Wizard</h2>
		</header>

		<p class="fc-intro">
			Prepare a StraboField project here before you go to the field: the study area, its maps saved for
			use without a connection, and the rock units of the area as geologic unit tags. StraboField offers
			the project for download when you sign in.
		</p>

<?php if($flash && !empty($flash['ok'])){ ?>
		<div class="fc-flash"><?php echo htmlspecialchars($flash['ok']); ?></div>
<?php } ?>
<?php if($flash && !empty($flash['err'])){ ?>
		<div class="fc-flash-err"><?php echo htmlspecialchars(implode(" ", (array)$flash['err'])); ?></div>
<?php } ?>

		<div class="fc-top">
			<div>
<?php if($full){ ?>
				<span class="fc-small">You have <?php echo FieldCamp::MAX_PROJECTS; ?> prepared projects, the most an account can hold. Delete one you no longer need to make room.</span>
<?php }else{ ?>
				<a href="/field_project?new=1" class="button primary small">New project</a>
<?php } ?>
			</div>
<?php if($isAdmin && $deletedProjects){ ?>
			<div>
<?php 	if($showDeleted){ ?>
				<a href="/field_project_wizard" class="button small">Hide deleted projects</a>
<?php 	}else{ ?>
				<a href="/field_project_wizard?deleted=1#fcDeleted" class="button small">Deleted projects (<?php echo count($deletedProjects); ?>)</a>
<?php 	} ?>
			</div>
<?php } ?>
		</div>

<?php if(!$projects){ ?>
		<div class="fc-empty">No prepared projects yet. Choose "New project" to set up the first one.</div>
<?php }else{ ?>
		<div class="fc-list">
<?php
	foreach($projects as $c){
		$state = FieldCamp::stateOf($db, $c);
		$na = count(FieldCampUnits::campAreas($c));
		// What the owner's app reported: which package it loaded (shown once any app has reported one).
		$loaded = '';
		if((string)($c->package_version ?? '') !== ''){
			$when = (string)$c->package_installed_date !== '' ? ' ' . htmlspecialchars(substr((string)$c->package_installed_date, 0, 10)) : '';
			$current = ($state['key'] === 'ready') ? FieldCampPackage::version($db, $c) : null;
			$loaded = ($current !== null && $current !== (string)$c->package_version)
				? "An older version was loaded in StraboField$when" : "Loaded in StraboField$when";
		}
?>
			<div class="fc-camp">
				<div>
					<div class="fc-camp-name">
						<?php echo htmlspecialchars($c->project_name); ?>
						<span class="fc-pill fc-pill-<?php echo $stateStyle[$state['key']]; ?>"><?php echo htmlspecialchars($state['label']); ?></span>
					</div>
					<div class="fc-meta">
						<span>Made <?php echo htmlspecialchars(substr((string)$c->created_date, 0, 10)); ?></span>
						<span><?php echo $na === 0 ? 'No study area yet' : ($na === 1 ? 'Study area set' : "$na study areas"); ?></span>
<?php if($loaded !== ''){ ?>
						<span><?php echo $loaded; ?></span>
<?php } ?>
<?php if($state['key'] === 'attention'){ ?>
						<span class="fc-preview-msg fc-bad"><?php echo htmlspecialchars($state['note']); ?>: <a href="/field_project?id=<?php echo (int)$c->pkey; ?>&amp;step=tiles">Offline maps</a></span>
<?php } ?>
					</div>
				</div>
				<div class="fc-camp-buttons">
					<a href="/field_project?id=<?php echo (int)$c->pkey; ?>" class="button small">Open</a>
<?php if($canDelete){ ?>
					<a href="/field_project?id=<?php echo (int)$c->pkey; ?>&amp;step=basics&amp;delete=1&amp;from=list#fcDelete" class="button small fc-delete-button">Delete...</a>
<?php } ?>
				</div>
			</div>
<?php
	}
?>
		</div>
<?php } ?>

<?php if($showDeleted){ ?>
		<h4 id="fcDeleted" style="margin-top:2em;">Deleted projects (admin)</h4>
		<div class="fc-mapnote">Deleted projects keep their data on the server. A restored one comes back on its owner's list, and its offline maps have to be built again.</div>
		<div class="fc-list">
<?php 	foreach($deletedProjects as $c){ ?>
			<div class="fc-camp">
				<div>
					<div class="fc-camp-name"><?php echo htmlspecialchars($c->project_name); ?></div>
					<div class="fc-meta">
						<span>Deleted <?php echo htmlspecialchars(substr((string)$c->deleted_date, 0, 16)); ?></span>
						<span>Owner: <?php echo htmlspecialchars((string)$c->owner_email); ?></span>
					</div>
				</div>
				<div>
					<form method="post" action="/field_camp_action" style="margin:0;">
						<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(FieldCamp::token()); ?>">
						<input type="hidden" name="action" value="camp_restore">
						<input type="hidden" name="id" value="<?php echo (int)$c->pkey; ?>">
						<button type="submit" class="button small">Restore</button>
					</form>
				</div>
			</div>
<?php 	} ?>
		</div>
<?php } ?>

		<div class="bottomSpacer"></div>
	</div>
</div>

<?php
include("includes/mfooter.php");
?>
