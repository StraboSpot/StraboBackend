<?php
/**
 * File: research_group.php
 * Description: One research group (?g=id), open to its active members: the
 *              group's landing page. Its projects first, as cards (owner,
 *              the caller's role, what was saved last, Overview and, for
 *              StraboExperimental, Add Experiment), then the people in it with their roles. The
 *              owner and managers invite people (one address or many pasted),
 *              change roles and remove people; everyone but a Viewer adds
 *              projects they own; a project's owner and the group's owner set
 *              a member's level on that one project and take the project out
 *              again; the owner also renames and deletes the group; anyone
 *              else can leave. Changes go through research_group_action.php.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("logincheck.php");
include("prepare_connections.php");
require_once(__DIR__ . '/researchgroups/lib/rg_web.php');
require_once(__DIR__ . '/researchgroups/lib/RgProjects.php');

$gid = isset($_GET['g']) ? (int)$_GET['g'] : 0;
$rgdb = rg_db($db);
$me = (int)$userpkey;
try {
	$g = RgGroups::group($rgdb, $gid, $me);
} catch (RgError $e) {
	// A message meant for this page (for example after being removed) moves to the list
	if (isset($_SESSION['rg_result']) && (int)$_SESSION['rg_result']['gid'] === $gid) {
		$_SESSION['rg_result']['gid'] = 0;
	} elseif (in_array($gid, array_map('intval', array_column(RgGroups::myInvitations($rgdb, $me), 'id')), true)) {
		$_SESSION['rg_result'] = array('gid' => 0, 'ok' => true, 'text' => 'You are invited to this group. Accept the invitation below to open it.');
	} else {
		$_SESSION['rg_result'] = array('gid' => 0, 'ok' => false, 'text' => $e->getMessage());
	}
	header('Location: /my_research_groups');
	exit();
}
$members = RgGroups::members($rgdb, $g);
$isOwner = $g['role'] === 'owner';
$manages = RgGroups::manages($g['role']);
$giveable = RgGroups::assignable($g['role']);
$csrf = rg_token();
$result = rg_take_result($gid);
$stateText = array('active' => 'Member', 'invited' => 'Invited', 'declined' => 'Declined');
// The StraboMicro and StraboField lists follow every change by themselves; this only catches what
// happened outside the group, such as someone deleting their own copy of a project
MsGroups::catchUp($rgdb, $gid);
RgField::catchUp($rgdb, $gid);
RgFieldLeaving::kick($rgdb); // (cron does this too)
$appIcon = array('experimental' => 'beaker', 'field' => 'pickaxe', 'micro' => 'microscope');
$appPage = array('experimental' => '/my_experimental_data', 'field' => '/my_field_data', 'micro' => '/my_micro_data');
$projects = RgProjects::listing($rgdb, $g, $me);
$mayAdd = RgProjects::mayAdd($g['role']);
// StraboField is mentioned only to people who can add such projects, or whose group has one
$showField = RgField::mayAdd($me) || in_array('field', array_column($projects, 'app'), true);
$addable = array();
foreach ($mayAdd ? RgProjects::APPS : array() as $app) {
	if ($app === 'field' && !RgField::mayAdd($me)) {
		continue; // sharing StraboField projects is still being tried out
	}
	$addable[$app] = RgProjects::addable($rgdb, $me, $app);
}
$addableCount = array_sum(array_map('count', $addable));
// What can be chosen, and the names of what cannot yet, by reason
$canAdd = array();
$cannotAdd = array();
foreach ($addable as $app => $list) {
	$canAdd[$app] = array();
	$cannotAdd[$app] = array();
	foreach ($list as $ap) {
		$why = $ap['shared'] ? 'shared' : (isset($ap['synced']) && !$ap['synced'] ? 'unsynced' : null);
		if ($why === null) {
			$canAdd[$app][] = $ap;
		} else {
			$cannotAdd[$app][$why][] = $ap['name'] !== '' ? $ap['name'] : 'Untitled project';
		}
	}
}
$firstApp = array_key_first(array_filter($canAdd) ?: array_filter($addable) ?: $addable);
$differs = $manages ? RgProjects::exceptionCounts($rgdb, $gid) : array();
// What happens to the projects a person added when they leave or are removed
$owned = array_count_values(array_map(function ($pr) { return (int)$pr['owner']['pkey']; }, $projects));
$withThem = function ($pkey, $you) use ($owned) {
	$n = isset($owned[$pkey]) ? $owned[$pkey] : 0;
	if ($n === 0) {
		return '';
	}
	$one = $n === 1;
	return ' The group keeps a copy of the ' . ($one ? 'project' : "$n projects") . ($you ? ' you' : ' they') . ' added, owned by the group\'s owner. '
		. ($you ? 'You keep your ' : 'They keep their ') . ($one ? 'original.' : 'originals.');
};
// Members whose level can be set on one project
$levelMembers = array();
foreach ($members as $m) {
	if (in_array($m['role'], RgGroups::LEVELS, true) && $m['state'] !== 'declined') {
		$levelMembers[] = $m;
	}
}
$ownerName = '';
$activeCount = 0;
foreach ($members as $m) {
	if ($m['state'] === 'active') {
		$activeCount++;
	}
	if ($m['role'] === 'owner') {
		$ownerName = (int)$m['user']['pkey'] === $me ? 'You' : $m['user']['name'];
	}
}
// Who gets access to a project I add, for the Add form: "the group's owner, 2 Editors and 1 Viewer"
$reach = array();
$invitedCount = 0;
foreach ($members as $m) {
	if ($m['state'] === 'active' && (int)$m['user']['pkey'] !== $me) {
		$reach[$m['role']] = (isset($reach[$m['role']]) ? $reach[$m['role']] : 0) + 1;
	} elseif ($m['state'] === 'invited') {
		$invitedCount++;
	}
}
$reachParts = array();
foreach ($reach as $role => $n) {
	$reachParts[$role] = $role === 'owner' ? 'the group\'s owner' : $n . ' ' . RgGroups::roleLabel($role) . ($n === 1 ? '' : 's');
}
$reachParts = array_values(array_filter(array_replace(array('owner' => null, 'manager' => null, 'editor' => null, 'contributor' => null, 'viewer' => null), $reachParts)));
$reachLast = array_pop($reachParts);
$reachText = $reachLast === null ? 'Nobody else is in the group yet.'
	: 'People with access right now: ' . (count($reachParts) > 0 ? implode(', ', $reachParts) . ' and ' : '') . $reachLast . '.';
if ($invitedCount > 0) {
	$reachText .= ' ' . $invitedCount . ($invitedCount === 1 ? ' more person has' : ' more people have') . ' been invited.';
}
$myLevelText = array('owner' => 'Yours', 'editor' => 'Editor', 'contributor' => 'Contributor', 'viewer' => 'Viewer');

include 'includes/mheader.php';
?>

<style>
<?php rg_panel_styles(); ?>
/* The group itself */
.rgHero { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:flex-start; gap:1em 2.5em; }
.rgHeroText { flex:1 1 24em; min-width:0; }
.rgHeroText h3 { font-size:1.5em; margin:0 0 0.2em 0; color:#ffffff; overflow-wrap:anywhere; }
.rgHeroText p { margin:0; color:rgba(255,255,255,0.8); }
.rgCounts { display:flex; flex-wrap:wrap; gap:0.7em 2em; }
.rgCount { display:flex; flex-direction:column; min-width:5.2em; }
.rgCount b { font-size:1.4em; font-weight:700; color:#ffffff; line-height:1.2; }
.rgCount span { font-size:0.82em; color:rgba(255,255,255,0.66); }
/* A project: one card across the panel, every card built the same */
.rgCard { background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:1em 1.2em; margin-bottom:0.9em; }
.rgCardHead { display:flex; align-items:center; gap:0.6em; color:rgba(255,255,255,0.8); font-size:0.92em; }
.rgCardHead img { width:26px; height:26px; opacity:0.9; object-fit:contain; }
.rgCardHead .rgWhat { color:rgba(255,255,255,0.62); }
.rgCardBtns { margin-left:auto; display:flex; flex-wrap:wrap; gap:0.5em; align-items:center; }
/* One size for every button of a card, wherever it stands */
.rgCardBtns .button { font-size:0.8em; min-width:13em; }
.rgCardFoot .button { font-size:0.736em; min-width:13em; } /* 0.8em of the head's 0.92em */
.rgCardName { margin:0.7em 0 0.25em 0; font-size:1.25em; line-height:1.3; overflow-wrap:anywhere; }
.rgCopy { display:inline-block; margin-left:0.4em; padding:0.1em 0.7em; border:1px solid rgba(255,255,255,0.45); border-radius:999px; color:rgba(255,255,255,0.8); font-size:0.6em; letter-spacing:0.04em; vertical-align:middle; white-space:nowrap; }
.rgTakeOut { flex:0 1 auto; max-width:100%; min-width:0; margin-left:auto; }
.rgTakeOut summary { cursor:pointer; line-height:2.2; font-size:0.95em; }
.rgTakeOut .rgForm { max-width:24em; margin-top:0.5em; }
.rgTakeOut .rgHelp { margin:0 0 0.7em 0; line-height:1.5; }
.rgTakeOut .button { margin:0 0.4em 0.5em 0; }
.rgFields { color:rgba(255,255,255,0.88); font-size:0.92em; line-height:1.55; }
.rgFields .rgLabel { color:rgba(255,255,255,0.55); margin-right:0.4em; font-weight:600; }
.rgFields .rgField { margin-right:1.6em; white-space:nowrap; }
.rgSub { margin:1em 0 0.3em 0; font-size:0.8em; text-transform:uppercase; letter-spacing:0.06em; color:rgba(255,255,255,0.6); }
.rgRecentRow { display:flex; justify-content:space-between; gap:1em; padding:0.3em 0; border-bottom:1px solid rgba(255,255,255,0.08); font-size:0.9em; line-height:1.4; }
.rgRecentRow > a, .rgRecentRow > .rgItem { min-width:0; overflow-wrap:anywhere; }
.rgRecentRow > span:last-child { white-space:nowrap; color:rgba(255,255,255,0.7); }
.rgNote { font-size:0.9em; color:rgba(255,255,255,0.62); }
.rgLeaving { margin:0.7em 0; padding:0.7em 0.9em; border-left:3px solid #e0a94a; background:rgba(224,169,74,0.1); font-size:0.95em; }
.rgLeaving .rgForm { margin:0.6em 0 0 0; }
.rgLeaving .button, .rgGuest .button { margin:0; }
.rgGuest { align-items:center; flex-wrap:wrap; }
.rgGuest .rgForm { display:inline-block; margin:0 0 0 0.4em; }
/* What the project's owner manages */
.rgCardFoot { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:flex-start; gap:8px 12px; margin-top:1em; }
.rgCardFoot .rgAccess { flex:1 1 20em; min-width:0; font-size:0.95em; }
.rgCardFoot .rgAccess summary { line-height:2.2; }
.rgCardFoot > .rgForm { flex:0 0 auto; margin-left:auto; }
.rgCard .rgLevels { margin-left:0; max-width:36em; }
.rgLevels .rgHelp { margin:0 0 0.6em 0; line-height:1.5; }
.rgCard .rgLevel { flex-wrap:nowrap; padding:0.3em 0; border-bottom:1px solid rgba(255,255,255,0.08); }
.rgCard .rgLevel .rgWho { flex:1 1 12em; min-width:0; }
.rgCard .rgLevel form { flex:0 1 16em; min-width:0; }
.rgCard .rgLevel select { min-width:0; width:100%; box-sizing:border-box; }
.rgCard .rgLevel .rgSaved { flex:0 0 3.5em; }
.rgAdd { margin-top:1.2em; padding-top:1em; border-top:1px solid rgba(255,255,255,0.12); }
.rgAdd .rgRow { margin-bottom:0.6em; }
/* Which application the project is from: one button each */
.rgApps { display:flex; flex-wrap:wrap; gap:0.8em; margin:1em 0; }
.rgApps[hidden], .rgAppPanel[hidden] { display:none; }
.rgApps .rgApp { border:0; font-family:inherit; display:flex; align-items:center; gap:0.8em; flex:0 1 17em; height:auto; padding:0.7em 1em; margin:0; line-height:1.4; text-align:left; font-size:1em; font-weight:400; letter-spacing:0; white-space:normal; border-radius:6px; background:rgba(255,255,255,0.04); box-shadow:inset 0 0 0 1px rgba(255,255,255,0.25); color:#ffffff !important; }
.rgApps .rgApp:hover { background:rgba(255,255,255,0.09); }
.rgApps .rgApp[aria-pressed="true"] { background:rgba(228,76,101,0.14); box-shadow:inset 0 0 0 2px #e44c65; }
.rgApp img { width:28px; height:28px; object-fit:contain; flex:0 0 auto; }
.rgApp small { display:block; font-size:0.82em; color:rgba(255,255,255,0.66); }
.rgAppPanel .rgHelp { margin-bottom:0.8em; }
.rgCannot summary { cursor:pointer; }
.rgCannot h5 { margin:1em 0 0.2em 0; color:#ffffff; font-size:0.95em; }
.rgCannot ul { margin:0; columns:16em; font-size:0.92em; }
.rgCannot li { overflow-wrap:anywhere; break-inside:avoid; }
@media (max-width: 736px) { .rgApps .rgApp { flex:1 1 100%; } }
@media (max-width: 736px) {
	.rgCardHead { flex-wrap:wrap; }
	.rgCardHead > img { flex:0 0 auto; }
	.rgCardHead > span:not(.rgCardBtns) { flex:1 1 0; min-width:0; }
	.rgCardBtns { margin-left:0; flex:1 1 100%; }
	.rgCardBtns .button { flex:1 1 0; min-width:0; max-width:13em; padding:0 0.8em; }
	.rgCard .rgLevel { flex-wrap:wrap; }
	.rgCard .rgLevel .rgWho, .rgCard .rgLevel form { flex:1 1 100%; }
}
.rgSetBy { display:block; opacity:0.7; font-size:0.85em; line-height:1.35; }
.rgTerms { margin:0 0 1em 1.2em; line-height:1.55; font-size:0.92em; color:rgba(255,255,255,0.8); }
.rgAdd h4 { margin:0 0 0.6em 0; color:#ffffff; font-size:1em; }
.rgDiffers { display:block; opacity:0.75; font-size:0.85em; }
.rgAccess summary { cursor:pointer; }
.rgLevels { margin:0.6em 0 0.4em 1.1em; }
.rgLevel { display:flex; align-items:center; gap:12px; flex-wrap:wrap; padding:0.25em 0; }
.rgLevel .rgWho { flex:0 1 14em; min-width:9em; }
.rgLevel select { width:auto; min-width:14em; max-width:100%; }
</style>

<!-- Main -->
<div id="main" class="wrapper style1">
	<div class="container">

		<header class="major">
			<h2>Research Group</h2>
		</header>

		<section id="content">
<?php rg_result_html($result, 'They will still see the invitation on their My Research Groups page.'); ?>
			<div class="rgBlock rgHero">
				<div class="rgHeroText">
					<h3><?php echo htmlspecialchars($g['name'])?></h3>
<?php if ($g['description'] !== '') { ?>
					<p><?php echo nl2br(htmlspecialchars($g['description']))?></p>
<?php } ?>
				</div>
				<div class="rgCounts">
					<div class="rgCount"><b><?php echo count($projects)?></b><span><?php echo count($projects) === 1 ? 'project' : 'projects'?></span></div>
					<div class="rgCount"><b><?php echo $activeCount?></b><span><?php echo $activeCount === 1 ? 'member' : 'members'?></span></div>
					<div class="rgCount"><b><?php echo htmlspecialchars($ownerName)?></b><span>owner</span></div>
					<div class="rgCount"><b><?php echo htmlspecialchars(RgGroups::roleLabel($g['role']))?></b><span>your role</span></div>
				</div>
			</div>

			<div class="rgBlock">
				<h3>Projects <small><?php echo count($projects)?></small></h3>
<?php if (count($projects) === 0) { ?>
				<p class="rgNote">There are no projects in this group yet.<?php echo $mayAdd ? '' : ' Everyone in the group except Viewers can add their own.'?></p>
<?php } ?>
<?php foreach ($projects as $pr) {
	// The project's own owner has no level to set
	$levelHere = $pr['canSetLevels'] ? array_filter($levelMembers, function ($m) use ($pr) { return (int)$m['user']['pkey'] !== (int)$pr['owner']['pkey']; }) : array();
	$micro = $pr['app'] === 'micro';
	$field = $pr['app'] === 'field' ? RgField::split($pr['projectId']) : null; // owner, id
	$overview = $micro ? '/microproject?id=' . $pr['projectKey'] : ($field !== null ? '/fpl/' . $field[1] . '?owner=' . $field[0]
		: '/experimental/overview_project.php?u=' . htmlspecialchars($pr['projectId']));
	$what = $micro ? 'micrograph' : ($field !== null ? 'dataset' : 'experiment');
?>
				<div class="rgCard">
					<div class="rgCardHead">
						<img src="/fullsearch/images/<?php echo $appIcon[$pr['app']]?>.png" alt="">
						<span><?php echo htmlspecialchars(RgProjects::APP_LABEL[$pr['app']])?> <span class="rgWhat">&middot; <?php echo $pr['itemCount']?> <?php echo $pr['itemCount'] === 1 ? $what : $what . 's'?><?php echo count($pr['recent']) > 0 && $pr['recent'][0]['savedOn'] !== '' ? ' &middot; Last saved ' . htmlspecialchars($pr['recent'][0]['savedOn']) : ''?></span></span>
						<span class="rgCardBtns">
<?php if ($micro) { ?>
							<a class="button small" href="/micro_history?project_id=<?php echo $pr['projectKey']?>">History</a>
<?php } elseif ($field === null && $pr['myLevel'] !== 'viewer') { ?>
							<a class="button small" href="/experimental/add_experiment?ppk=<?php echo $pr['projectKey']?>">Add Experiment</a>
<?php } ?>
<?php if ($pr['viewable']) { ?>
							<a class="button primary small" href="<?php echo $overview?>" target="_blank" rel="noopener">Overview</a>
<?php } ?>
						</span>
					</div>
					<h4 class="rgCardName"><?php if ($pr['viewable']) { ?><a href="<?php echo $overview?>" target="_blank" rel="noopener"><?php echo htmlspecialchars($pr['name'])?></a><?php } else { echo htmlspecialchars($pr['name']); } ?><?php if ($pr['origin'] !== '') { ?> <span class="rgCopy">Group Copy</span><?php } ?></h4>
<?php if ($pr['origin'] !== '') { ?>
					<div class="rgNote"><?php echo htmlspecialchars($pr['origin'])?></div>
<?php } ?>
					<div class="rgFields">
						<span class="rgField"><span class="rgLabel">Owner</span><?php echo htmlspecialchars($pr['mine'] ? 'You' : $pr['owner']['name'])?></span>
						<span class="rgField"><span class="rgLabel">Your role</span><?php echo $pr['mine'] ? 'Owner' : $myLevelText[$pr['myLevel']]?></span>
					</div>
<?php if (!$pr['viewable']) { ?>
					<div class="rgNote">The overview for the website is still being prepared. It appears here in a few minutes.</div>
<?php } ?>
<?php if ($micro) { ?>
					<div class="rgNote">To work in this project, open it in StraboMicro with File &gt; Open Remote Project.</div>
<?php } elseif ($field !== null) { ?>
					<div class="rgNote"><?php echo $pr['myLevel'] === 'viewer' ? 'To see this project in the field, download it' : 'To work in this project, download it'?> in the StraboField app, from the projects on the server.<?php echo $pr['myLevel'] === 'viewer' ? '' : ' Everyone changes only the datasets they made themselves.'?></div>
<?php } ?>
<?php if ($pr['leaving'] !== null) { $lv = $pr['leaving']; ?>
					<div class="rgLeaving">
<?php if ($lv['due'] || $lv['failed']) { ?>
						<div><?php echo $lv['failed'] ? 'This project is leaving the group, but the group\'s copy could not be made yet. It is tried again every hour, and the project stays shared until then.'
							: ($lv['copy'] === false ? 'This project is leaving the group now.' : 'This project is leaving the group. ' . ($lv['copy'] ? 'The group\'s copy' : 'If others have worked in it, the group\'s copy')
								. ' is being made and takes its place in a few minutes.')?></div>
<?php } else { ?>
						<div><b>Leaves the group on <?php echo htmlspecialchars($lv['on'])?>.</b> Please upload any work you still have on a device before then; the server cannot take it afterwards. <?php echo $lv['copy'] ? 'The group then gets its own copy.' : ($lv['copy'] === null ? 'If others have worked in it by then, the group gets its own copy.' : 'The group does not keep a copy.')?></div>
<?php } ?>
<?php if ($lv['canKeep']) { ?>
						<form method="post" action="/research_group_action" class="rgForm">
							<?php echo rg_form_fields($gid, $csrf)?>
							<input type="hidden" name="action" value="keep_project">
							<input type="hidden" name="gpid" value="<?php echo $pr['id']?>">
							<button type="submit" class="button small">Keep in the Group</button>
						</form>
<?php } ?>
					</div>
<?php } ?>
<?php if (count($pr['leftOut']) > 0) {
	$outNames = array_map(function ($u) use ($me) { return $u['pkey'] === $me ? 'You' : $u['name']; }, $pr['leftOut']);
	$outOne = count($outNames) === 1 && $outNames[0] !== 'You';
?>
					<div class="rgNote"><?php echo htmlspecialchars(implode(', ', $outNames))?> cannot open this project yet, because <?php echo $outOne ? 'this person already has' : 'they already have'?> <?php echo $field !== null ? 'or work' . ($outOne ? 's' : '') . ' in another copy of this same project on StraboSpot (as with a project handed out to a class). Once that one is deleted, or no longer shared with them, this one appears.' : 'their own project with the same id on StraboSpot (an upload of a copy, for example). Once that one is deleted from StraboSpot, this one appears.'?></div>
<?php } ?>
					<div class="rgSub">Recently saved</div>
<?php if (count($pr['recent']) === 0) { ?>
					<div class="rgNote">No <?php echo $what?>s yet.</div>
<?php } ?>
<?php foreach ($pr['recent'] as $re) { ?>
					<div class="rgRecentRow">
<?php if ($micro || $field !== null) { ?>
						<span class="rgItem"><?php echo htmlspecialchars($re['label'])?></span>
<?php } else { ?>
						<a href="/experimental/view_experiment?e=<?php echo $re['pkey']?>"><?php echo htmlspecialchars($re['label'])?></a>
<?php } ?>
						<span><?php echo $re['savedOn'] !== '' ? htmlspecialchars($re['savedOn']) . ' &middot; ' : ''?><?php echo htmlspecialchars($re['savedBy'])?></span>
					</div>
<?php } ?>
<?php if (count($pr['guests']) > 0) { ?>
					<div class="rgSub">Guests</div>
					<div class="rgNote">Let in at the outcrop from StraboField Lite. They are in this project only, not in the group.</div>
<?php foreach ($pr['guests'] as $gu) { ?>
					<div class="rgRecentRow rgGuest">
						<span class="rgItem"><?php echo htmlspecialchars($gu['user']['name'])?> &middot; <?php echo $gu['level'] === 'edit' ? 'can add data' : 'can only look'?></span>
						<span>
<?php if ($manages) { ?>
							<form method="post" action="/research_group_action" class="rgForm">
								<?php echo rg_form_fields($gid, $csrf)?>
								<input type="hidden" name="action" value="invite_guest">
								<input type="hidden" name="gpid" value="<?php echo $pr['id']?>">
								<input type="hidden" name="pkey" value="<?php echo (int)$gu['user']['pkey']?>">
								<input type="hidden" name="role" value="<?php echo $gu['level'] === 'edit' ? 'contributor' : 'viewer'?>">
								<button type="submit" class="button small">Invite to Group</button>
							</form>
<?php } ?>
<?php if ($pr['canRemove']) { ?>
							<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm('Remove this guest from the project?')">
								<?php echo rg_form_fields($gid, $csrf)?>
								<input type="hidden" name="action" value="remove_guest">
								<input type="hidden" name="gpid" value="<?php echo $pr['id']?>">
								<input type="hidden" name="pkey" value="<?php echo (int)$gu['user']['pkey']?>">
								<button type="submit" class="button small">Remove</button>
							</form>
<?php } ?>
						</span>
					</div>
<?php } ?>
<?php } ?>
<?php if ($pr['canRemove'] || count($levelHere) > 0) { ?>
					<div class="rgCardFoot">
<?php if (count($levelHere) > 0) { ?>
						<details class="rgAccess"<?php echo count($pr['exceptions']) > 0 ? ' open' : ''?>>
							<summary>Who can do what in this project<span data-set-here="<?php echo $pr['id']?>"><?php echo count($pr['exceptions']) > 0 ? ' (' . count($pr['exceptions']) . ' set here)' : ''?></span></summary>
							<div class="rgLevels">
								<p class="rgHelp"><?php echo $pr['mine'] && !$isOwner ? 'You and the group\'s owner can set these.' : ($pr['mine'] ? 'Only you can set these.' : 'You and the project\'s owner can set these.')?> The latest change counts. The group's owner and managers can always edit the project.</p>
<?php foreach ($levelHere as $lm) {
	$lpkey = (int)$lm['user']['pkey'];
	$set = isset($pr['exceptions'][$lpkey]) ? $pr['exceptions'][$lpkey] : 'default';
?>
								<div class="rgLevel">
									<span class="rgWho"><?php echo htmlspecialchars($lm['user']['name'])?><?php echo $lm['state'] === 'invited' ? ' (invited)' : ''?><span class="rgSetBy"><?php echo isset($pr['setNotes'][$lpkey]) ? htmlspecialchars($pr['setNotes'][$lpkey]) : ''?></span></span>
									<form method="post" action="/research_group_action" class="rgForm rgAuto">
										<?php echo rg_form_fields($gid, $csrf)?>
										<input type="hidden" name="action" value="access">
										<input type="hidden" name="gpid" value="<?php echo $pr['id']?>">
										<input type="hidden" name="pkey" value="<?php echo $lpkey?>">
										<select name="access" data-level-of="<?php echo $lpkey?>" aria-label="What <?php echo htmlspecialchars($lm['user']['name'])?> can do in <?php echo htmlspecialchars($pr['name'])?>">
											<option value="default"<?php echo $set === 'default' ? ' selected' : ''?>>Group role (<?php echo RgGroups::roleLabel($lm['role'])?>)</option>
<?php foreach (RgProjects::ACCESS as $a) { ?>
											<option value="<?php echo $a?>"<?php echo $set === $a ? ' selected' : ''?>><?php echo RgProjects::accessLabel($a)?></option>
<?php } ?>
										</select>
									</form>
									<span class="rgSaved" aria-live="polite"></span>
								</div>
<?php } ?>
							</div>
						</details>
<?php } ?>
<?php if ($pr['canRemove'] && $pr['leaving'] === null) { ?>
<?php if ($pr['mine'] || (int)$pr['owner']['pkey'] === (int)$g['owner_pkey']) {
	$ask = 'Take this project out of the group? The members lose access to it. The project itself is not changed.'
		. ($pr['waits'] ? ' Others can change it, so it stays shared for ' . RgFieldLeaving::DAYS . ' more days for uploads from the field.' . ($isOwner ? '' : ' If they have worked in it, the group then gets a copy, owned by the group\'s owner.') : '')
		. ($field === null && $pr['othersWorked'] ? ' Others in the group have worked in it, so the group keeps a copy, owned by the group\'s owner.' : '');
?>
						<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($ask))?>)">
							<?php echo rg_form_fields($gid, $csrf)?>
							<input type="hidden" name="action" value="remove_project">
							<input type="hidden" name="gpid" value="<?php echo $pr['id']?>">
							<button type="submit" class="button small">Take Out of Group</button>
						</form>
<?php } else { /* someone else's project: the group's owner chooses */ ?>
						<details class="rgTakeOut">
							<summary>Take out of group...</summary>
							<form method="post" action="/research_group_action" class="rgForm">
								<?php echo rg_form_fields($gid, $csrf)?>
								<input type="hidden" name="action" value="remove_project">
								<input type="hidden" name="gpid" value="<?php echo $pr['id']?>">
								<p class="rgHelp"><?php echo htmlspecialchars($pr['owner']['name'])?> keeps the original, and the group loses access to it. With a copy, the group goes on working in a project that you own.<?php echo $field !== null ? ($pr['waits'] ? ' Either way it stays shared for ' . RgFieldLeaving::DAYS . ' more days for uploads from the field.' : '') : ''?></p>
								<button type="submit" name="keep" value="1" class="button primary small">Take Out, Keep a Copy</button>
								<button type="submit" name="keep" value="0" class="button small">Take Out, No Copy</button>
							</form>
						</details>
<?php } ?>
<?php } ?>
					</div>
<?php } ?>
				</div>
<?php } ?>
<?php if (count($projects) > 0) { ?>
				<p class="rgHelp">The group's projects are also listed on each member's <?php if ($showField) { ?><a href="/my_field_data">My StraboField Data</a>, <?php } ?><a href="/my_micro_data">My StraboMicro Data</a> and <a href="/my_experimental_data">My StraboExperimental Data</a> pages.</p>
<?php } ?>
<?php if ($mayAdd) { ?>
				<div class="rgAdd">
					<h4>Add your project to this group</h4>
<?php if ($addableCount > 0) { ?>
					<ul class="rgTerms">
						<li>Everyone in the group gets access at their group role, including people who join later. <?php echo $isOwner ? 'The group\'s managers' : 'The group\'s owner and managers'?> can edit everything in it.</li>
						<li><?php echo htmlspecialchars($reachText)?></li>
						<li>You still own the project. Only you can make it public or delete it, and it has to leave the group before you can delete it.</li>
<?php if (!$isOwner) { ?>
						<li>If you leave the group or are removed, the group keeps a copy of this project, owned by the group's owner. You keep your original.</li>
<?php } ?>
						<li>Once it is added, you can set a different level for one person on this project, or hide it from them.</li>
					</ul>
					<div class="rgApps" role="group" aria-label="Application" hidden>
<?php foreach ($addable as $app => $list) { ?>
						<button type="button" class="rgApp" data-app="<?php echo $app?>" aria-pressed="false" aria-controls="rgAdd-<?php echo $app?>">
							<img src="/fullsearch/images/<?php echo $appIcon[$app]?>.png" alt="">
							<span><?php echo htmlspecialchars(RgProjects::APP_LABEL[$app])?><small><?php $n = count($canAdd[$app]); echo $n === 0 ? 'none to add' : ($n === 1 ? '1 project to add' : $n . ' projects to add')?></small></span>
						</button>
<?php } ?>
					</div>
<?php foreach ($addable as $app => $list) {
	$label = RgProjects::APP_LABEL[$app];
	$dataPage = $appPage[$app];
?>
					<div class="rgAppPanel" id="rgAdd-<?php echo $app?>">
<?php if (count($canAdd[$app]) > 0) { ?>
						<form method="post" action="/research_group_action">
							<?php echo rg_form_fields($gid, $csrf)?>
							<input type="hidden" name="action" value="add_project">
							<div class="rgRow">
								<select name="project" aria-label="Which of your <?php echo $label?> projects" required>
									<option value="" selected disabled>Choose a <?php echo $label?> project...</option>
<?php foreach ($canAdd[$app] as $ap) { ?>
									<option value="<?php echo $app . ':' . htmlspecialchars($ap['project_id'])?>"><?php echo htmlspecialchars($ap['name'] !== '' ? $ap['name'] : 'Untitled project')?></option>
<?php } ?>
								</select>
								<button type="submit" class="button primary small">Add to Group</button>
							</div>
						</form>
<?php } elseif (count($list) > 0) { ?>
						<p class="rgHelp">None of your <?php echo $label?> projects can be added right now. The reasons are below.</p>
<?php } else { ?>
						<p class="rgHelp">You have no <?php echo $label?> project to add: each of yours is already in a research group, or you have not made one yet.</p>
<?php } ?>
<?php if ($app === 'micro') { ?>
						<p class="rgHelp">Everyone needs StraboMicro 2.0.55 or newer to open the project. Its people are then managed here, not in the app.</p>
<?php } elseif ($app === 'field') { ?>
						<p class="rgHelp">Members find the project in the StraboField app, among the projects on the server. In StraboField everyone changes only the datasets they made themselves, so Editor and Contributor are the same there. While others are in the project, you edit it in the app and not on the website.</p>
<?php if (!$isOwner) { ?>
						<p class="rgHelp">If you leave the group or take the project out, it stays shared for <?php echo RgFieldLeaving::DAYS?> more days, so that they can upload work done in the field.</p>
<?php } ?>
<?php } else { ?>
						<p class="rgHelp">Group members can also see the samples used in the project and link them to their own work in the group.</p>
<?php } ?>
<?php if (count($cannotAdd[$app]) > 0) { $n = array_sum(array_map('count', $cannotAdd[$app])); ?>
						<details class="rgCannot">
							<summary><?php echo $n === 1 ? '1 project' : $n . ' projects'?> that cannot be added yet</summary>
<?php foreach ($cannotAdd[$app] as $why => $names) { ?>
							<h5><?php echo $why === 'shared' ? 'Shared with individual collaborators' : 'Not synced'?> (<?php echo count($names)?>)</h5>
							<p class="rgHelp"><?php echo $why === 'shared'
								? 'A project is shared either with a research group or with individual collaborators, not both. First remove the people on its Collaborators page (under Options on <a href="' . $dataPage . '">My ' . $label . ' Data</a>).'
								: 'Open the project in StraboMicro and turn on sync for it first.'?></p>
							<ul><?php foreach ($names as $name) { ?><li><?php echo htmlspecialchars($name)?></li><?php } ?></ul>
<?php } ?>
						</details>
<?php } ?>
					</div>
<?php } ?>
					<script>
					// One application at a time; without JavaScript both lists show, one under the other
					(function () {
						var apps = document.querySelector('.rgApps'), buttons = apps.querySelectorAll('.rgApp');
						function show(app) {
							buttons.forEach(function (b) {
								var on = b.dataset.app === app;
								b.setAttribute('aria-pressed', on ? 'true' : 'false');
								document.getElementById('rgAdd-' + b.dataset.app).hidden = !on;
							});
						}
						buttons.forEach(function (b) { b.addEventListener('click', function () { show(b.dataset.app); }); });
						apps.hidden = false;
						show(<?php echo json_encode($firstApp)?>);
					})();
					</script>
<?php } else { ?>
				<p class="rgHelp">You have no project to add: each of yours is already in a research group, or you have not made one yet. <a href="/experimental/add_project">Add a StraboExperimental project</a></p>
<?php } ?>
				</div>
<?php } ?>
			</div>

			<div class="rgBlock">
				<h3>People <small><?php echo count($members)?></small></h3>
<?php if (!$manages) { ?>
				<p class="rgHelp">Only the group's owner and managers can change this list.</p>
<?php } ?>
				<div class="rgPeople<?php echo $manages ? ' rgManages' : ''?>">
					<div class="rgPerson rgPersonHead">
						<div class="rgPName">Name</div>
						<div class="rgPEmail">Email</div>
						<div class="rgPRole">Role</div>
						<div class="rgPState">Status</div>
<?php if ($manages) { ?>
						<div class="rgPActs">&nbsp;</div>
<?php } ?>
					</div>
<?php foreach ($members as $m) {
	$pkey = (int)$m['user']['pkey'];
	$email = $m['user']['email'];
?>
					<div class="rgPerson">
							<div class="rgPName"><?php echo htmlspecialchars($m['user']['name'])?><?php echo $pkey === $me ? ' (you)' : ''?></div>
							<div class="rgPEmail"><?php echo htmlspecialchars($email)?></div>
							<div class="rgPRole">
<?php if (count($m['canChange']) > 0) { ?>
								<form method="post" action="/research_group_action" class="rgForm rgAuto">
									<?php echo rg_form_fields($gid, $csrf)?>
									<input type="hidden" name="action" value="role">
									<input type="hidden" name="pkey" value="<?php echo $pkey?>">
									<select name="role" aria-label="Role of <?php echo htmlspecialchars($m['user']['name'])?>">
<?php foreach ($m['canChange'] as $r) { ?>
										<option value="<?php echo $r?>"<?php echo $r === $m['role'] ? ' selected' : ''?>><?php echo RgGroups::roleLabel($r)?></option>
<?php } ?>
									</select>
								</form>
<?php } else { ?>
								<?php echo htmlspecialchars(RgGroups::roleLabel($m['role']))?>

<?php } ?>
<?php if ($manages) { ?>
								<span class="rgSaved" aria-live="polite"></span>
								<span class="rgDiffers" data-differs="<?php echo $pkey?>"><?php echo isset($differs[$pkey]) ? 'differs on ' . $differs[$pkey] . ($differs[$pkey] === 1 ? ' project' : ' projects') : ''?></span>
<?php } ?>
							</div>
							<div class="rgPState"><?php echo htmlspecialchars(isset($stateText[$m['state']]) ? $stateText[$m['state']] : $m['state'])?></div>
<?php if ($manages) { ?>
							<div class="rgPActs">
<?php if ($m['canRemove']) { ?>
								<div class="rgActions">
<?php if ($m['state'] !== 'active' && $email !== '' && in_array($m['role'], $giveable, true)) { ?>
									<form method="post" action="/research_group_action" class="rgForm">
										<?php echo rg_form_fields($gid, $csrf)?>
										<input type="hidden" name="action" value="invite">
										<input type="hidden" name="emails" value="<?php echo htmlspecialchars($email)?>">
										<input type="hidden" name="role" value="<?php echo htmlspecialchars($m['role'])?>">
										<button type="submit" class="button small" title="Send this person the invitation email again"><?php echo $m['state'] === 'invited' ? 'Send again' : 'Invite again'?></button>
									</form>
<?php } ?>
<?php
	$removeLabel = $m['state'] === 'active' ? 'Remove' : ($m['state'] === 'invited' ? 'Withdraw' : 'Clear');
	$removeAsk = $m['state'] === 'active'
		? 'Remove this person from the group? They lose access to the group\'s projects. What they entered stays.' . $withThem($pkey, false)
		: ($m['state'] === 'invited' ? 'Withdraw this invitation?' : 'Clear this declined invitation from the list?');
?>
									<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode($removeAsk))?>)">
										<?php echo rg_form_fields($gid, $csrf)?>
										<input type="hidden" name="action" value="remove">
										<input type="hidden" name="pkey" value="<?php echo $pkey?>">
										<button type="submit" class="button small"><?php echo $removeLabel?></button>
									</form>
								</div>
<?php } ?>
							</div>
<?php } ?>
					</div>
<?php } ?>
				</div>
			</div>

<?php if ($manages) { ?>
			<div class="rgBlock">
				<h3>Invite people</h3>
				<form method="post" action="/research_group_action">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="invite">
					<label for="rgEmails">Email addresses</label>
					<textarea id="rgEmails" name="emails" placeholder="jane@example.edu, sam@example.edu"></textarea>
					<p class="rgHelp">One address or many, up to 100 at a time. Separate them with commas, spaces or new lines, or paste a list from an email or a column from a spreadsheet. Each person needs a StraboSpot account.</p>
					<div class="rgRow">
						<label for="rgRole" style="margin:0;">Role</label>
						<select id="rgRole" name="role">
<?php foreach (array_reverse($giveable) as $r) { ?>
							<option value="<?php echo $r?>"<?php echo $r === 'contributor' ? ' selected' : ''?>><?php echo RgGroups::roleLabel($r)?></option>
<?php } ?>
						</select>
						<button type="submit" class="button primary small">Send Invitations</button>
					</div>
					<p class="rgHelp">The role applies to every project in the group:</p>
					<ul class="rgHelp rgRoles">
						<li>Viewers can only look.</li>
						<li>Contributors add anything, change or delete what they added, and can add their own projects to the group.</li>
						<li>Editors can change anything, and can add their own projects to the group.<?php echo $showField ? ' (In StraboField everyone changes only the datasets they made themselves.)' : ''?></li>
<?php if ($isOwner) { ?>
						<li>Managers can do the same as Editors in every project, and can invite and remove people.</li>
<?php } ?>
					</ul>
				</form>
			</div>
<?php } ?>

<?php if ($isOwner) { ?>
			<div class="rgBlock">
				<h3>Group settings</h3>
				<form method="post" action="/research_group_action">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="rename">
					<label for="rgName">Name</label>
					<input type="text" id="rgName" name="name" maxlength="<?php echo RgGroups::NAME_MAX?>" value="<?php echo htmlspecialchars($g['name'])?>" required>
					<label for="rgDescription">Description (optional)</label>
					<textarea id="rgDescription" name="description" maxlength="<?php echo RgGroups::DESCRIPTION_MAX?>"><?php echo htmlspecialchars($g['description'])?></textarea>
					<button type="submit" class="button small">Save</button>
				</form>
			</div>
<?php } ?>

			<div class="rgActions rgEnd">
				<a href="/my_research_groups" class="button primary small">Back to My Research Groups</a>
<?php if ($isOwner) { ?>
				<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm('Delete this research group? Its members lose access to each other\'s projects. Every project stays with its owner, and no copies are made.')">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="delete">
					<button type="submit" class="button small">Delete Group</button>
				</form>
<?php } else { ?>
				<form method="post" action="/research_group_action" class="rgForm" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode('Leave this research group? You lose access to its projects. What you entered stays.' . $withThem($me, true)))?>)">
					<?php echo rg_form_fields($gid, $csrf)?>
					<input type="hidden" name="action" value="leave">
					<button type="submit" class="button small">Leave Group</button>
				</form>
<?php } ?>
			</div>
		</section>

	<div class="bottomSpacer"></div>

	</div>
</div>

<?php rg_autosave_script(); ?>

<?php
include 'includes/mfooter.php';
