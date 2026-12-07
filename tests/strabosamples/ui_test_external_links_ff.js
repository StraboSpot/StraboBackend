/* External links on a sample, in REAL Firefox (Ellen Nelson, 2026-12-07): the Edit Metadata
 * popup of the Sample Overview adds, changes and removes links, the page draws them as links
 * that open elsewhere, and a bad address is stopped with a sentence, in the popup.
 *
 * Fixture: user 94896, sample "elinkui-a", a forged session; all removed at the end.
 * Needs `playwright` resolvable (NODE_PATH or the CWD) + firefox installed.
 *
 * Run from the www dir:  node tests/strabosamples/ui_test_external_links_ff.js [screenshot dir]
 * PASS: exit 0 + final line "ok": true
 */
const { firefox } = require('playwright');
const { execFileSync } = require('child_process');

const BASE = 'http://localhost';
const OWNER = 94896;
const SHOTS = process.argv[2] || null;
const php = (code) => execFileSync('docker', ['exec', 'strabo-php', 'php', '-r',
  'chdir("/srv/app/www"); $_SERVER["DOCUMENT_ROOT"]="/srv/app/www"; require "includes/config.inc.php"; require "db.php"; ' + code], { encoding: 'utf8' });
const TEARDOWN = `foreach (array("sample_changelog","sample_subsystem_links") as $t) $db->query("DELETE FROM strabosamples.$t WHERE sample_userpkey = ${OWNER}");
  $db->query("DELETE FROM strabosamples.samples WHERE userpkey = ${OWNER}"); $db->query("DELETE FROM users WHERE pkey = ${OWNER}");
  foreach (glob("/var/lib/php/sessions/sess_elinkui*") as $f) @unlink($f);`;
const SETUP = TEARDOWN + `
  $db->query("INSERT INTO users (pkey, firstname, lastname, email, password, hash, active, deleted) VALUES (${OWNER}, 'Links', 'Browser', 'elinkui@test.strabospot.org', 'x', 'x', TRUE, FALSE)");
  $db->query("INSERT INTO strabosamples.samples (id, userpkey, name, description, created_by, modified_by) VALUES ('elinkui-a', ${OWNER}, 'UI-1', 'Browser fixture', ${OWNER}, ${OWNER})");
  $sid = "elinkui" . substr(bin2hex(random_bytes(16)), 0, 19); $p = "/var/lib/php/sessions/sess_" . $sid;
  file_put_contents($p, 'loggedin|s:3:"yes";userpkey|i:${OWNER};LAST_ACTIVITY|i:' . time() . ';'); chmod($p, 0600); @chown($p, "www-data"); @chgrp($p, "www-data");
  echo $sid;`;
const stored = () => php(`echo $db->get_var("SELECT coalesce(external_links::text, 'null') FROM strabosamples.samples WHERE id = 'elinkui-a' AND userpkey = ${OWNER}");`).trim();

let fails = 0;
const check = (label, cond, detail) => {
  if (!cond) fails++;
  console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (!cond && detail !== undefined ? '  -- ' + (typeof detail === 'string' ? detail : JSON.stringify(detail)) : ''));
};
let made = false;
const cleanup = () => { if (made) { try { php(TEARDOWN); } catch (e) { console.error('teardown failed', e.message); } made = false; } };
process.on('unhandledRejection', (e) => { console.error(e); cleanup(); process.exit(2); });

(async () => {
  const sid = php(SETUP).trim();
  made = true;
  const browser = await firefox.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  await ctx.addCookies([{ name: 'PHPSESSID', value: sid, domain: 'localhost', path: '/' }]);
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  const shot = async (name) => { if (SHOTS) await page.screenshot({ path: SHOTS + '/' + name + '.png' }); };
  const open = async () => { await page.goto(BASE + '/samples/' + OWNER + '/elinkui-a', { waitUntil: 'load' }); await page.waitForSelector('#sd-metadata-fields div'); };
  const openModal = async () => { await page.click('#sd-edit-btn'); await page.waitForSelector('#em-modal-overlay:not([hidden])'); };
  const rows = () => page.locator('#em-links .em-links-row');
  const metaLinks = () => page.locator('#sd-metadata-fields a[rel~="nofollow"]').evaluateAll((as) => as.map((a) => [a.textContent, a.getAttribute('href'), a.target, a.rel]));
  const save = async () => { await page.click('#em-modal-submit'); };

  // ---- 1. A sample without links ----
  await open();
  check('no External Links line on a sample without links', !(await page.locator('#sd-metadata-fields').textContent()).includes('External Links'));
  await openModal();
  check('the popup shows the External Links part, with no rows and an Add link button', await rows().count() === 0 && await page.locator('#em-links-add').isVisible());
  await shot('1-popup-empty');

  // ---- 2. Add two links and save ----
  await page.click('#em-links-add');
  check('Add link makes a row and puts the cursor in its name box', await rows().count() === 1 && await page.evaluate(() => document.activeElement.classList.contains('em-links-name')));
  await rows().nth(0).locator('.em-links-name').fill('MagIC');
  await rows().nth(0).locator('.em-links-url').fill('https://earthref.org/MagIC/12345');
  await page.click('#em-links-add');
  await rows().nth(1).locator('.em-links-url').fill('https://www.earthchem.org/sample/7?a=1&b=2');
  await shot('2-popup-two-rows');
  const box = await page.locator('#em-modal-overlay .em-modal').boundingBox();
  const fits = await rows().evaluateAll((els) => els.map((r) => { const b = r.getBoundingClientRect(); const k = [...r.children].map((c) => c.getBoundingClientRect()); return [b.left, b.right, k.every((c) => c.top < b.bottom && c.bottom > b.top && c.width > 20)]; }));
  check('each row sits on one line inside the popup', fits.every((f) => f[0] >= box.x && f[1] <= box.x + box.width && f[2]), fits);
  await save();
  await page.waitForSelector('#em-modal-overlay[hidden]', { state: 'attached' });
  let links = await metaLinks();
  check('the page shows both links at once, the second under its site\'s name', JSON.stringify(links.map((l) => l.slice(0, 2))) === JSON.stringify([['MagIC', 'https://earthref.org/MagIC/12345'], ['earthchem.org', 'https://www.earthchem.org/sample/7?a=1&b=2']]), links);
  check('they open in a new tab and hand nothing to the other site', links.every((l) => l[2] === '_blank' && /noopener/.test(l[3]) && /noreferrer/.test(l[3])), links);
  check('the line is labelled External Links', (await page.locator('#sd-metadata-fields').textContent()).includes('External Links:'));
  check('saved on the server', stored().includes('earthref.org/MagIC/12345') && stored().includes('earthchem.org/sample/7'), stored());
  await shot('3-page-with-links');

  // ---- 3. After a reload: still there, and the popup is filled in ----
  await open();
  links = await metaLinks();
  check('after a reload the links are still on the page', links.length === 2, links);
  await openModal();
  const filled = await rows().evaluateAll((els) => els.map((r) => [r.querySelector('.em-links-name').value, r.querySelector('.em-links-url').value]));
  check('the popup opens with both rows filled in', JSON.stringify(filled) === JSON.stringify([['MagIC', 'https://earthref.org/MagIC/12345'], ['earthchem.org', 'https://www.earthchem.org/sample/7?a=1&b=2']]), filled);

  // ---- 4. A bad address is stopped in the popup ----
  await page.click('#em-links-add');
  await rows().nth(2).locator('.em-links-name').fill('PetDB');
  await save();
  let err = (await page.locator('#em-modal-error').textContent()).trim();
  check('a name without an address: a sentence, the popup stays', err.includes('PetDB') && await page.locator('#em-modal-overlay').isVisible(), err);
  await rows().nth(2).locator('.em-links-url').fill('search.earthchem.org/petdb/1');
  await save();
  err = (await page.locator('#em-modal-error').textContent()).trim();
  check('an address without http: a sentence, the popup stays, nothing saved', err.includes('http://') && await page.locator('#em-modal-overlay').isVisible() && !stored().includes('petdb'), err);
  await shot('4-popup-error');
  await rows().nth(2).locator('.em-links-url').fill('javascript:alert(1)');
  await save();
  check('a javascript: address is stopped too', (await page.locator('#em-modal-error').textContent()).includes('http://') && !stored().includes('javascript'));

  // ---- 5. Remove rows ----
  await rows().nth(2).locator('.em-links-remove').click();
  await rows().nth(0).locator('.em-links-remove').click();
  check('the remove buttons take rows away', await rows().count() === 1);
  await save();
  await page.waitForSelector('#em-modal-overlay[hidden]', { state: 'attached' });
  links = await metaLinks();
  check('one link left on the page and on the server', links.length === 1 && links[0][0] === 'earthchem.org' && !stored().includes('MagIC'), [links, stored()]);
  await openModal();
  await rows().nth(0).locator('.em-links-remove').click();
  await save();
  await page.waitForSelector('#em-modal-overlay[hidden]', { state: 'attached' });
  check('removing the last one removes the line and empties the column', !(await page.locator('#sd-metadata-fields').textContent()).includes('External Links') && stored() === 'null', stored());

  // ---- 6. Cancel discards; a narrow window; larger type ----
  await openModal();
  await page.click('#em-links-add');
  await rows().nth(0).locator('.em-links-url').fill('https://example.org/not-saved');
  await page.click('#em-modal-cancel');
  await openModal();
  check('Cancel throws typed rows away', await rows().count() === 0 && stored() === 'null');
  await page.click('#em-links-add');
  await rows().nth(0).locator('.em-links-name').fill('MagIC');
  await rows().nth(0).locator('.em-links-url').fill('https://earthref.org/MagIC/12345');
  await page.setViewportSize({ width: 390, height: 800 });
  const nb = await page.locator('#em-modal-overlay .em-modal').boundingBox();
  const kids = await rows().nth(0).evaluate((r) => [...r.children].map((c) => { const b = c.getBoundingClientRect(); return [b.left, b.right, b.width]; }));
  check('on a phone-wide window every box of the row stays inside the popup', kids.every((k) => k[0] >= nb.x - 1 && k[1] <= nb.x + nb.width + 1 && k[2] > 20), kids);
  await shot('5-popup-narrow');
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.evaluate(() => { document.documentElement.style.fontSize = '125%'; });
  const lb = await page.locator('#em-modal-overlay .em-modal').boundingBox();
  const lk = await rows().nth(0).evaluate((r) => { const b = r.getBoundingClientRect(); return [b.left, b.right, [...r.children].every((c) => { const k = c.getBoundingClientRect(); return k.top < b.bottom && k.bottom > b.top; })]; });
  check('with larger type the row still sits on one line inside the popup', lk[0] >= lb.x && lk[1] <= lb.x + lb.width && lk[2], lk);
  await shot('6-popup-larger-type');

  check('no script errors on the page', errors.length === 0, errors);
  await browser.close();
  cleanup();
  console.log(JSON.stringify({ ok: fails === 0, fails }));
  process.exit(fails ? 1 : 0);
})();
