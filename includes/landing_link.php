<?php
/**
 * File: includes/landing_link.php
 * Description: The short landing page links (strabospot.org/d/<code>) of
 *              StraboField datasets and projects, and the page that hands one
 *              out (landingpage.php, field_project_link.php). land.php follows
 *              them. landing_pages.datasetid says what a code stands for:
 *              "<dataset id>" (links made before 2026-12-27),
 *              "dataset:<id>:<owner>" or "project:<id>:<owner>". The owner is
 *              there because ids repeat across accounts. A code is never
 *              changed or taken back: it may be in print.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 */

class LandingLink
{
	/** The link already made for this key, or ''. */
	public static function existing($db, $key)
	{
		$hash = (string)$db->get_var_prepared("SELECT hash FROM landing_pages WHERE datasetid = $1", array($key));
		return $hash === '' ? '' : "https://strabospot.org/d/$hash";
	}

	/** The link for this key, made on the first call. */
	public static function get($db, $key)
	{
		$link = self::existing($db, $key);
		for ($try = 0; $link === '' && $try < 20; $try++) {
			$new = '';
			for ($i = 0; $i < 6; $i++) $new .= '23456789abcdefghjkmnpqrstuvwxyz'[random_int(0, 30)];
			// Nothing is added when the code is taken, or when another request made this link meanwhile.
			$db->prepare_query("INSERT INTO landing_pages (hash, datasetid) VALUES ($1, $2) ON CONFLICT DO NOTHING", array($new, $key));
			$link = self::existing($db, $key);
		}
		return $link;
	}

	/**
	 * The page's content. $name null = not found. $note is HTML of our own.
	 * $what: 'Dataset' or 'Project'.
	 */
	public static function show($what, $name, $link, $page, $note = '')
	{
		$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?>
			<!-- Main -->
				<div id="main" class="wrapper style1">
					<div class="container">

						<header class="major">
							<h2><?php echo $what?> Landing Page</h2>
						</header>
<?php if($name === null){ ?>
						<p style="text-align:center;"><?php echo $what?> not found.</p>
<?php }else{ ?>
						<div style="max-width:560px;margin:0 auto;text-align:center;">
							<h3><?php echo $h($name !== '' ? $name : 'Untitled ' . strtolower($what))?></h3>
<?php if($link !== ''){ ?>
							<p>Use this link in letters and publications:</p>
							<input id="copybox" type="text" value="<?php echo $h($link)?>" readonly aria-label="Landing page link" onclick="this.select();" style="text-align:center;">
<?php } ?>
							<ul class="actions special" style="margin-top:20px;">
<?php if($link !== ''){ ?>
								<li><a class="button primary" role="button" href="#" id="copylink" data-clipboard-text="<?php echo $h($link)?>">Copy Link</a></li>
<?php } ?>
								<li><a class="button" href="<?php echo $h($page)?>" target="_blank">View <?php echo $what?> Page</a></li>
							</ul>
<?php if($note !== ''){ ?>
							<p id="privatenote"><?php echo $note?></p>
<?php } ?>
						</div>
<?php if($link !== ''){ ?>
						<script>
							document.getElementById('copylink').addEventListener('click', function(e){ e.preventDefault(); });
							new ClipboardJS('#copylink').on('success', function(e){
								e.clearSelection();
								e.trigger.textContent = 'Copied';
								setTimeout(function(){ e.trigger.textContent = 'Copy Link'; }, 2000);
							});
						</script>
<?php } ?>
<?php } ?>
					<div class="bottomSpacer"></div>

					</div>
				</div>
<?php
	}
}
