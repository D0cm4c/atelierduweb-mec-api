// Test mock du PRÉ-REMPLISSAGE (module-prefill.php) contre une maquette fidèle
// du VRAI formulaire de réservation MEC de l'événement 11110
// (https://atelierduweb.be/formation/gerez-vos-mots-de-passe-facilement-327/).
//
// Principe : on extrait le <script> injecté par le plugin (celui qui tourne en
// wp_footer quand l'URL contient des paramètres adw_*), on remplace le
// `var data = <?php echo $json; ?>;` par les données de test (ce que Gimaweb
// mettrait dans l'URL ?adw_prenom=...&adw_membre=...), et on l'exécute dans un
// jsdom qui contient la fixture tests/fixtures/form-11110.html.
//
// Vérifié :
//  - nom complet + email remplis (sélecteurs structurels MEC)
//  - champs reg remplis par data-field-id (26 membre, 2 naissance, 4 CP, 5 tél
//    même avec un libellé trompeur, 6 genre en radio, 7 statut en select)
//  - champ statut arrivé ENSUITE (étape AJAX, MutationObserver) → rempli aussi
//  - JAMAIS touchés : compteur de billets book[tickets][1001][count], champs
//    cachés (action/event_id/_wpnonce), champ déjà rempli (adresse), champ sans
//    correspondance (bfixed 8)
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const racine = path.join(__dirname, '..');
let ok = 0, tout = 0;
const verifie = (label, cond, extra) => {
    tout++;
    if (cond) { ok++; console.log(`  ✅ ${label}`); }
    else { console.log(`  ❌ ${label}`, extra !== undefined ? JSON.stringify(extra) : ''); }
};

// ---- 1. extraire le vrai script injecté par module-prefill.php ----
const php = fs.readFileSync(path.join(racine, 'includes', 'module-prefill.php'), 'utf8');
const mScript = php.match(/<script>\s*([\s\S]*?)<\/script>/);
verifie('script prefill extrait de module-prefill.php', !!mScript && mScript[1].includes('ADWPrefill'));
let js = mScript[1];

// données = ce que le plugin aurait reçu en ?adw_* (convention Gimaweb)
const data = {
    prenom: 'Jean', nom: 'Dupont', email: 'jean.dupont@test.be',
    tel: '0475/123 456', membre: '1234', adresse: 'Rue de la Loi 1',
    code_postal: '1000', date_naissance: '1970-05-15', genre: 'M',
    statut: 'Actiris', age: '56', nom_complet: 'Jean Dupont'
};
js = js.replace('var data = <?php echo $json; ?>;', `var data = ${JSON.stringify(data)};`);
verifie('var data injectée (remplace le PHP)', js.includes('var data = {"prenom":"Jean"'));

// ---- 2. charger la fixture du vrai formulaire 11110 ----
const html = fs.readFileSync(path.join(__dirname, 'fixtures', 'form-11110.html'), 'utf8');
const dom = new JSDOM(html, { url: 'https://atelierduweb.be/formation/gerez-vos-mots-de-passe-facilement-327/?method=mec-booking-modal', runScripts: 'outside-only', pretendToBeVisual: true });
const win = dom.window;

// jsdom ne fait pas de layout : on simule des éléments visibles (le vrai site les rend visibles)
Object.defineProperty(win.HTMLElement.prototype, 'offsetWidth', { get() { return 100; }, configurable: true });
Object.defineProperty(win.HTMLElement.prototype, 'offsetHeight', { get() { return 20; }, configurable: true });
win.HTMLElement.prototype.getClientRects = function () { return [{ width: 100, height: 20 }]; };

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

(async () => {
    await new Promise((r) => { if (win.document.readyState === 'complete') r(); else win.addEventListener('load', r); });

    // ---- 3. exécuter le script du plugin dans la page ----
    win.eval(js);
    await sleep(150); // 1er tick synchrone + marge

    const q = (sel) => win.document.querySelector(sel);
    const val = (name) => { const f = win.document.querySelector(`[name="${name}"]`); return f ? (f.type === 'radio' || f.type === 'checkbox' ? (f.checked ? f.value : '') : f.value) : undefined; };

    verifie('nom complet rempli (book[tickets][1001][reg][1][name])', val('book[tickets][1001][reg][1][name]') === 'Jean Dupont', val('book[tickets][1001][reg][1][name]'));
    verifie('email rempli (reg][0][email])', val('book[tickets][1001][reg][0][email]') === 'jean.dupont@test.be', val('book[tickets][1001][reg][0][email]'));
    verifie('n° membre rempli par data-field-id=26', val('book[tickets][1001][reg][26]') === '1234', val('book[tickets][1001][reg][26]'));
    verifie('date de naissance remplie par data-field-id=2', val('book[tickets][1001][reg][2]') === '1970-05-15', val('book[tickets][1001][reg][2]'));
    verifie('code postal rempli par data-field-id=4', val('book[tickets][1001][reg][4]') === '1000', val('book[tickets][1001][reg][4]'));
    verifie('tél rempli par data-field-id=5 (libellé trompeur ignoré)', val('book[tickets][1001][reg][5]') === '0475/123 456', val('book[tickets][1001][reg][5]'));
    const genreM = win.document.querySelector('input[name="book[tickets][1001][reg][6]"][value="M"]');
    const genreF = win.document.querySelector('input[name="book[tickets][1001][reg][6]"][value="F"]');
    verifie('genre M : radio « Masculin » cochée, « Féminin » non', genreM && genreM.checked && genreF && !genreF.checked);

    // ---- 4. JAMAIS touchés ----
    verifie('compteur de billets NON touché (reste 1)', q('[name="book[tickets][1001][count]"]').value === '1');
    verifie('champ caché action NON touché', q('[name="action"]').value === 'mec_book_form');
    verifie('champ caché event_id NON touché', q('[name="event_id"]').value === '11110');
    verifie('champ caché _wpnonce NON touché', q('[name="_wpnonce"]').value === 'abc123');
    verifie('adresse DÉJÀ remplie NON écrasée (idempotent)', val('book[tickets][1001][reg][3]') === 'Ancienne adresse 12', val('book[tickets][1001][reg][3]'));
    verifie('champ fixe sans correspondance (bfixed 8) NON rempli', q('[name="book[fields][8]"]').value === '');

    // ---- 5. étape AJAX : le champ Statut arrive APRÈS (MutationObserver) ----
    await sleep(300);
    const ul = q('.mec-book-reg-fields');
    const li = win.document.createElement('li');
    li.className = 'mec-book-reg-field mec-book-reg-field-select';
    li.setAttribute('data-ticket-id', '1001');
    li.setAttribute('data-field-id', '7');
    li.innerHTML = '<label>Statut</label><select name="book[tickets][1001][reg][7]">' +
        '<option value="">--</option><option value="cpas">CPAS</option>' +
        '<option value="actiris">Actiris</option><option value="pensionne">Pensionné</option></select>';
    ul.appendChild(li);
    await sleep(900); // le MutationObserver + les ticks rattrapent
    const sel7 = q('[name="book[tickets][1001][reg][7]"]');
    verifie('statut arrivé en AJAX (étape 2) rempli par data-field-id=7 → Actiris', sel7 && sel7.value === 'actiris', sel7 && sel7.value);

    // ---- 6. re-exécution du script = garde ADWPrefill (pas de double traitement) ----
    win.eval(js);
    await sleep(100);
    verifie('garde window.ADWPrefill : re-exécution sans effet de bord', q('[name="book[tickets][1001][count]"]').value === '1' && val('book[tickets][1001][reg][26]') === '1234');

    console.log(`\n🏁 Prefill mock (formulaire réel 11110) : ${ok}/${tout} tests OK`);
    win.close();
    process.exit(ok === tout ? 0 : 1);
})().catch((e) => { console.log('❌ EXCEPTION', e); process.exit(1); });
