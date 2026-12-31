<?php
/**
 * File: help_research_groups.php
 * Description: Help guide for Research Groups. Linked from help.php and the
 *              research group pages for people who can use groups
 *              (RgPilot::canStart, everyone once RgPilot::isOpen). What it
 *              says about StraboField follows StraboField's own switch, as on
 *              the group's page. The rules it describes are in
 *              researchgroups/lib/RgGroups.php and RgProjects.php: change
 *              this text with them.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

include("includes/mheader.php");
require_once(__DIR__ . '/researchgroups/lib/RgGroups.php');

$showField = RgField::mayAdd((int)($_SESSION['userpkey'] ?? 0));
$days = RgFieldLeaving::DAYS;

/** One screenshot, linked to its full-size file. $w = its width in CSS pixels (the files are 1.5x). */
function gh_fig($file, $w, $alt, $caption) {
	$src = '/includes/mimages/groups_help/' . $file . '.webp';
	echo '<figure class="gh-fig"><a href="' . $src . '" target="_blank" rel="noopener" title="Open full size"><img src="' . $src
		. '" width="' . (int)$w . '" alt="' . htmlspecialchars($alt, ENT_QUOTES) . '" loading="lazy"></a><figcaption>' . $caption . '</figcaption></figure>';
}
?>

<style>
.gh { max-width: 60em; margin: 0 auto; color: rgba(255,255,255,0.85); line-height: 1.7; }
.gh h2 { color: #fff; font-size: 1.6em; font-weight: 300; margin: 2.2em 0 0.6em; padding-bottom: 0.3em;
	border-bottom: 1px solid rgba(255,255,255,0.15); scroll-margin-top: 100px; }
.gh h3 { color: #fff; font-size: 1.15em; font-weight: 400; margin: 1.6em 0 0.4em; }
.gh ul, .gh ol { margin: 0 0 1.2em 1.4em; }
.gh li { margin-bottom: 0.35em; }
.gh strong { color: #fff; }
.gh a { color: #e44c65; }
.gh a:hover { color: #f06880; }
.gh-lead { font-size: 1.1em; }
.gh-note { background: #2a2a3a; border-left: 3px solid #e44c65; padding: 0.9em 1.2em; margin: 1.2em 0; border-radius: 3px; }
.gh-note p:last-child { margin-bottom: 0; }
.gh-toc { background: #2a2a3a; padding: 1em 1.4em; border-radius: 4px; margin: 1.5em 0 2em; }
.gh-toc ol { margin: 0.4em 0 0 1.2em; columns: 2; column-gap: 2.5em; }
.gh-toc li { break-inside: avoid; }
.gh-fig { margin: 1.3em 0 1.8em; text-align: center; }
.gh-fig img { max-width: 100%; height: auto; border: 1px solid rgba(255,255,255,0.15); border-radius: 4px; }
.gh-fig figcaption { font-size: 0.9em; color: rgba(255,255,255,0.6); margin-top: 0.5em; }
.gh-steps { counter-reset: gh; list-style: none; margin-left: 0 !important; }
.gh-steps > li { counter-increment: gh; position: relative; padding-left: 2.4em; margin-bottom: 0.8em; }
.gh-steps > li::before { content: counter(gh); position: absolute; left: 0; top: 0.1em; width: 1.7em; height: 1.7em;
	border-radius: 50%; background: #e44c65; color: #fff; text-align: center; line-height: 1.7em; font-size: 0.9em; }
/* Pairs: a name and what it means, side by side; stacked on a phone */
.gh-pairs { margin: 1em 0 1.6em; border-top: 1px solid rgba(255,255,255,0.1); }
.gh-pairs > div { display: grid; grid-template-columns: 13em minmax(0, 1fr); gap: 0 1.4em; padding: 0.7em 0.6em; border-bottom: 1px solid rgba(255,255,255,0.1); }
.gh-pairs dt { color: #fff; font-weight: 600; }
.gh-pairs dd { margin: 0; }
.gh-top { font-size: 0.85em; text-align: right; margin-top: -0.6em; }
.gh-faq dt { color: #fff; font-weight: 600; margin-top: 1.1em; }
.gh-faq dd { margin: 0.3em 0 0 0; }
@media (max-width: 736px) {
	.gh-toc ol { columns: 1; }
	.gh-pairs > div { grid-template-columns: minmax(0, 1fr); padding: 0.7em 0; }
}
</style>

<!-- Main -->
<div id="main" class="wrapper style1">
	<div class="container">

		<header class="major">
			<h2>Research Groups</h2>
		</header>

		<div class="gh">

		<p class="gh-lead">A <strong>research group</strong> is the people you work with, such as a lab. Its
		members add their own projects to it, and everyone can then work in those projects together. You invite
		people once, and they reach every project in the group.</p>

		<nav class="gh-toc" aria-label="Contents">
			<strong>Contents</strong>
			<ol>
				<li><a href="#start">Start a group</a></li>
				<li><a href="#invite">Invite people</a></li>
				<li><a href="#roles">What each role can do</a></li>
				<li><a href="#add">Add a project</a></li>
				<li><a href="#work">Work in the group's projects</a></li>
				<li><a href="#levels">Change one person's level on one project</a></li>
				<li><a href="#out">Take a project out of the group</a></li>
				<li><a href="#leave">When someone leaves</a></li>
				<li><a href="#single">Sharing with just one or two people</a></li>
				<li><a href="#faq">Questions</a></li>
			</ol>
		</nav>

		<!-- ================================================================ -->
		<h2 id="start">1. Start a group</h2>

		<p>Open <a href="/my_research_groups">My Research Groups</a> from the menu under your email address. Give
		the group a name, add a description if you like, and click <strong>Create Group</strong>. You are now the
		group's owner.</p>

		<?php gh_fig('start', 720, 'The form to start a research group', 'Starting a group on My Research Groups.'); ?>

		<p>The usual next steps are to invite your people and add your projects, in either order.</p>

		<!-- ================================================================ -->
		<h2 id="invite">2. Invite people</h2>

		<ol class="gh-steps">
			<li>On the group's page, go to <strong>Invite people</strong> and enter their email addresses: one, or a
			whole list pasted from an email or a spreadsheet, up to 100 at a time.</li>
			<li>Choose the <strong>role</strong> they will all get. You can change it for each person later.</li>
			<li>Click <strong>Send Invitations</strong>. The page tells you what happened to each address.</li>
		</ol>

		<p>Everyone you invite needs a StraboSpot account that uses the address you entered. Addresses without an
		account are listed for you, so you can ask those people to make one and then invite them again.</p>

		<h3>If you were invited</h3>

		<p>You get an email, and the invitation waits for you on
		<a href="/my_research_groups">My Research Groups</a>. Click <strong>Accept</strong> to join. Until you
		accept, you cannot see the group's projects and nothing changes in your account.</p>

		<?php gh_fig('invite', 760, 'An invitation with Accept and Decline buttons', 'An invitation on My Research Groups.'); ?>

		<!-- ================================================================ -->
		<h2 id="roles">3. What each role can do</h2>

		<p>A person's role applies to every project in the group.</p>

		<dl class="gh-pairs">
			<div><dt>Viewer</dt><dd>Can look at everything, and change nothing.</dd></div>
			<div><dt>Contributor</dt><dd>Can add data, and change or delete what they added themselves. Can add their
			own projects to the group. A good choice for most students and co-workers.</dd></div>
			<div><dt>Editor</dt><dd>Can add, change and delete anyone's data. Can add their own projects to the
			group.</dd></div>
			<div><dt>Manager</dt><dd>The same as an Editor in every project, and can also invite people, remove them
			and change their roles. A manager cannot do this to the owner or to another manager.</dd></div>
			<div><dt>Owner</dt><dd>Everything a manager can do. The owner also names the managers, takes projects out
			of the group, and renames or deletes the group. Each group has one owner.</dd></div>
		</dl>

<?php if ($showField) { ?>
		<p>StraboField is a little different: everyone there changes only the datasets they made themselves, so
		Editor and Contributor are the same.</p>

<?php } ?>
		<p>The <strong>People</strong> list on the group's page shows everyone and their role. The owner and
		managers change a role by choosing another one; it is saved right away.</p>

		<?php gh_fig('people', 860, 'The People list of a research group, with names, roles and buttons', 'The People list as the group\'s owner sees it. Aisha Karim has been invited and has not answered yet.'); ?>

		<p class="gh-top"><a href="#main">Back to top</a></p>

		<!-- ================================================================ -->
		<h2 id="add">4. Add a project</h2>

		<p>Everyone except Viewers can add projects, and only projects they own. On the group's page, under
		<strong>Add your project to this group</strong>, choose the application, choose the project, and click
		<strong>Add to Group</strong>.</p>

		<?php gh_fig('add', 820, 'The form to add a project to a research group', 'Adding a project. The form tells you who gets access.'); ?>

		<ul>
			<li><strong>The project stays yours.</strong> Only you can make it public or delete it, and it has to
			leave the group before you can delete it.</li>
			<li><strong>Everyone gets access at their role</strong>, including people who join later.</li>
			<li><strong>The group keeps a copy if you leave.</strong> You keep your original. See
			<a href="#leave">When someone leaves</a>.</li>
		</ul>

		<p>Some projects cannot be added right away. The form lists yours with the reason:</p>

		<ul>
			<li><strong>Already shared with individual collaborators.</strong> A project is shared either with a
			group or with individual people, not both. Remove the people on the project's Collaborators page
			first.</li>
			<li><strong>A StraboMicro project that is not synced.</strong> Open it in StraboMicro and turn on sync
			for it first.</li>
		</ul>

		<p>A project can be in only one group at a time.</p>

		<!-- ================================================================ -->
		<h2 id="work">5. Work in the group's projects</h2>

		<p>The group's page shows each project with its owner, your role in it and what was saved last.
		<strong>Overview</strong> opens the project's page on the website. The projects are also listed on your
		<?php if ($showField) { ?><a href="/my_field_data">My StraboField Data</a>, <?php } ?><a href="/my_micro_data">My StraboMicro Data</a> and
		<a href="/my_experimental_data">My StraboExperimental Data</a> pages, together with your own.</p>

		<?php gh_fig('projects', 860, 'Three projects on a research group\'s page', 'A group\'s projects. They can belong to different members.'); ?>

		<dl class="gh-pairs">
<?php if ($showField) { ?>
			<div><dt>StraboField</dt><dd>Download the project in the StraboField app, from the projects on the server.
			Make a dataset of your own in it for your data. While others are in a project, its owner edits it in the
			app and not on the website.</dd></div>
<?php } ?>
			<div><dt>StraboMicro</dt><dd>Open the project in StraboMicro with <strong>File &gt; Open Remote
			Project</strong>. Everyone needs version 2.0.55 or newer. <strong>History</strong> on the group's page
			shows who changed what.</dd></div>
			<div><dt>StraboExperimental</dt><dd>Work on the website: <strong>Add Experiment</strong> on the group's
			page starts a new one, and you open an existing one by clicking it. You can also see the samples used in
			the group's projects and link them to your own work in the group.</dd></div>
		</dl>

		<!-- ================================================================ -->
		<h2 id="levels">6. Change one person's level on one project</h2>

		<p>Sometimes one person should do more, or less, in a single project. Open <strong>Who can do what in this
		project</strong> on the project's card and choose a level for that person: Editor, Contributor, Viewer or
		<strong>No access</strong>, which hides the project from them. <strong>Group role</strong> puts it back to
		normal.</p>

		<?php gh_fig('card', 820, 'The levels of three people on one project', 'Tom is a Contributor in the group, but only a Viewer in this project.'); ?>

		<p>The project's owner and the group's owner can do this. The group's owner and managers can always edit
		every project, so they are not in the list.</p>

		<p class="gh-top"><a href="#main">Back to top</a></p>

		<!-- ================================================================ -->
		<h2 id="out">7. Take a project out of the group</h2>

		<p>The project's owner and the group's owner can take a project out, with <strong>Take Out of Group</strong>
		on its card. The other members then lose access to it. The project itself is not changed, and it stays with
		its owner.</p>

		<p>If others have worked in it, their work should not be lost to the group, so the group can keep a
		<strong>copy</strong>:</p>

		<dl class="gh-pairs">
			<div><dt>You take out your own project</dt><dd>The group keeps a copy if someone else has worked in
			it.</dd></div>
			<div><dt>The group's owner takes out a member's project</dt><dd>The group's owner chooses whether to keep a
			copy.</dd></div>
			<div><dt>The group's owner takes out their own project</dt><dd>No copy is made.</dd></div>
		</dl>

		<p>The copy belongs to the group's owner, is marked <strong>Group Copy</strong>, and is private. It holds
		everything that was in the project at that moment, and still shows who added what. From then on the
		original and the copy are separate projects: a change in one does not reach the other.</p>

<?php if ($showField) { ?>
		<h3 id="field-days">StraboField projects leave after <?php echo $days?> days</h3>

		<p>Work done in the field reaches the server only when somebody uploads it. So when others in the group can
		change a StraboField project, it stays shared for <?php echo $days?> more days after it is taken out or its
		owner leaves. Those people get an email asking them to <strong>upload what is still on their
		devices</strong>. The server cannot take it afterwards. If a copy is kept, it is made on that day; download
		the copy in the app to go on working.</p>

<?php } ?>
		<div class="gh-note">
			<p><strong>Before a StraboMicro project leaves the group,</strong> ask everyone to sync their work in it.
			The copy holds what has reached the server.</p>
		</div>

		<!-- ================================================================ -->
		<h2 id="leave">8. When someone leaves</h2>

		<p>Click <strong>Leave Group</strong> at the bottom of the group's page to leave. The owner and managers
		remove a person with <strong>Remove</strong> in the People list. Both work the same way:</p>

		<ul>
			<li>The person loses access to the group's projects.</li>
			<li>What they entered in other people's projects stays there.</li>
			<li>Projects they added go with them, and the group keeps a copy of each, owned by the group's
			owner.<?php if ($showField) { ?> (StraboField projects <a href="#field-days">leave after <?php echo $days?> days</a>.)<?php } ?></li>
		</ul>

		<p>The group's owner cannot leave. When the group is no longer needed, the owner can delete it: members lose
		access to each other's projects, every project stays with its owner, and <strong>no copies are
		made</strong>.</p>

		<!-- ================================================================ -->
		<h2 id="single">9. Sharing with just one or two people</h2>

		<p>For one project and a colleague or two, you do not need a group. On
		<a href="/my_experimental_data">My StraboExperimental Data</a> or
		<a href="/my_micro_data">My StraboMicro Data</a>, choose <strong>Collaborators</strong> under the project's
		Options and invite them there, as Editor, Contributor or Viewer.</p>

		<p>Use a group when the same people work together on several projects, or when people come and go.</p>

		<!-- ================================================================ -->
		<h2 id="faq">10. Questions</h2>

		<dl class="gh-faq">
			<dt>Can I be in more than one group?</dt>
			<dd>Yes, with a different role in each. Each project can be in only one of them.</dd>

			<dt>Can people outside the group see our projects?</dt>
			<dd>No. Adding a project to a group does not make it public. A project that its owner has made public can
			be seen by everyone, as always.</dd>

			<dt>Someone did not get the invitation email.</dt>
			<dd>They do not need it: the invitation is also on their
			<a href="/my_research_groups">My Research Groups</a> page. Check that you invited the address of their
			StraboSpot account. <strong>Send again</strong> in the People list sends the email once more.</dd>

			<dt>Why does the group's page say that someone cannot open a project yet?</dt>
			<dd>That person already has a project with the same id on StraboSpot, for example because they uploaded a
			copy of it. The group's page says what to do.</dd>

			<dt>I own a group and want to delete my StraboSpot account.</dt>
			<dd>Delete the group first. If you are only a member, closing your account counts as leaving: the group
			keeps copies of the projects you added.</dd>
		</dl>

		<p style="margin-top: 2em;">Something not covered here? Write to
		<a href="mailto:strabospot@gmail.com?subject=Research Groups Question">strabospot@gmail.com</a>, or see the
		<a href="/help">Help page</a>.</p>

		</div>

	<div class="bottomSpacer"></div>

	</div>
</div>

<?php
include 'includes/mfooter.php';
