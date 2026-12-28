/**
 * Test de bout en bout de l'API Gestion de stage (sécurité lot 1 + logique lot 2).
 *
 * Prérequis : base Docker démarrée + API lancée (serve.bat).
 * Lancement : node scripts/test-api.mjs   (depuis gestion-stage-api)
 *
 * Le script crée des comptes de test uniques (horodatés), joue le parcours
 * étudiant -> entreprise -> admin, et vérifie les codes HTTP attendus.
 * L'admin utilisé est un compte jetable, créé puis supprimé par le script.
 */
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const API = process.env.API_URL ?? 'http://127.0.0.1:8000/api';

// --- L'admin des tests est un compte JETABLE (scripts/admin-de-test.php) :
//     on ne dépend pas du vrai compte administrateur.
const PHP = process.env.PHP_BIN ?? 'C:\\php85\\php.exe';
const adminDeTestArgs = (args) => execFileSync(PHP, ['-d', 'error_reporting=24575', fileURLToPath(new URL('./admin-de-test.php', import.meta.url)), ...args], { encoding: 'utf8' }).trim();
/** Remet à zéro les compteurs anti-abus (inscriptions, connexions) entre deux parties du test */
const remettreLimites = () => execFileSync(PHP, ['-d', 'error_reporting=24575', fileURLToPath(new URL('../artisan', import.meta.url)), 'cache:clear', '-q'], { encoding: 'utf8' });
const adminDeTest = (action) => execFileSync(PHP, ['-d', 'error_reporting=24575', fileURLToPath(new URL('./admin-de-test.php', import.meta.url)), action], { encoding: 'utf8' }).trim();
const [ADMIN_EMAIL, ADMIN_PASSWORD] = adminDeTest('creer').split(' ');
process.on('exit', () => { try { adminDeTest('supprimer'); } catch { /* déjà supprimé */ } });

let ok = 0, ko = 0;

/** Appelle l'API et renvoie { status, body }. */
async function call(method, path, { token, body } = {}) {
  const res = await fetch(API + path, {
    method,
    headers: {
      Accept: 'application/json',            // force les réponses JSON (pas de redirection)
      'Content-Type': 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    body: body ? JSON.stringify(body) : undefined,
    // Une requête sans réponse (serveur de dev bloqué) échoue au lieu de figer les tests
    signal: AbortSignal.timeout(60000),
  });
  const text = await res.text();
  let json; try { json = JSON.parse(text); } catch { json = text; }
  return { status: res.status, body: json };
}

/** Envoi multipart/form-data (upload de fichier). */
async function callForm(path, token, champs) {
  const fd = new FormData();
  for (const [k, v] of Object.entries(champs)) {
    if (v?.blob) fd.append(k, v.blob, v.nom); // fichier
    else if (typeof v === 'boolean') fd.append(k, v ? '1' : '0'); // booléen (règle « boolean » de Laravel)
    else fd.append(k, String(v));             // champ texte
  }
  const res = await fetch(API + path, {
    method: 'POST',
    headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: fd,
    signal: AbortSignal.timeout(60000),
  });
  const text = await res.text();
  let json; try { json = JSON.parse(text); } catch { json = text; }
  return { status: res.status, body: json };
}

/** Petit PDF minimal valide (pour tester l'upload). */
const pdf = () => ({
  blob: new Blob(['%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF'], { type: 'application/pdf' }),
  nom: 'mon-cv.pdf',
});

const texte = () => ({ blob: new Blob(['pas un pdf'], { type: 'text/plain' }), nom: 'note.txt' });

/** Vérifie le code HTTP et affiche le résultat. */
function check(label, res, attendu) {
  const bon = Array.isArray(attendu) ? attendu.includes(res.status) : res.status === attendu;
  bon ? ok++ : ko++;
  const detail = bon ? '' : `  -> reçu ${res.status} : ${JSON.stringify(res.body).slice(0, 200)}`;
  console.log(`${bon ? '✅' : '❌'} [${res.status}] ${label}${detail}`);
  return res;
}

/**
 * Connexion en deux étapes (double authentification) :
 * /login -> challenge, puis lecture du code dans storage/logs/laravel.log
 * (MAIL_MAILER=log en local : ligne "[OTP-DEV] email : code"), puis vérification.
 */
const JOURNAL = new URL('../storage/logs/laravel.log', import.meta.url);
function dernierCode(email) {
  const lignes = readFileSync(JOURNAL, 'utf8').split(/\r?\n/).filter((l) => l.includes(`[OTP-DEV] ${email} :`));
  return lignes.at(-1)?.split(':').pop().trim();
}
function dernierLien(email) {
  const lignes = readFileSync(JOURNAL, 'utf8').split(/\r?\n/).filter((l) => l.includes(`[LIEN-DOSSIER-DEV] ${email} :`));
  return lignes.at(-1)?.split(':').pop().trim();
}
function dernierLienInvitation(email) {
  const lignes = readFileSync(JOURNAL, 'utf8').split(/\r?\n/).filter((l) => l.includes(`[LIEN-INVITATION-DEV] ${email} :`));
  return lignes.at(-1)?.split(':').pop().trim();
}
function dernierCodeReinit(email) {
  const lignes = readFileSync(JOURNAL, 'utf8').split(/\r?\n/).filter((l) => l.includes(`[OTP-DEV] reinitialisation ${email} :`));
  return lignes.at(-1)?.split(':').pop().trim();
}
async function connecter(label, identifiants) {
  const etape1 = check(`${label} — mot de passe (code envoyé)`, await call('POST', '/login', { body: identifiants }), 202);
  if (etape1.body?.access_token) { ko++; console.log('❌ Jeton délivré AVANT la saisie du code'); }
  const code = dernierCode(identifiants.email);
  return check(`${label} — code à 6 chiffres`, await call('POST', '/login/otp/verifier', {
    body: { challenge: etape1.body?.challenge, code },
  }), 200);
}

const t = Date.now();
const etu = {
  email: `etudiant.${t}@test.gn`, password: 'MotDePasse123', cgu: true, type_profil: 'etudiant', pays: 'Sénégal',
  prenom: 'Aïssata', nom: 'Camara', sexe: 'Féminin', date_naissance: '2003-05-12', telephone: '+221 77 000 00 00',
  etablissement: `Université Cheikh Anta Diop ${t}`, faculte: 'Faculté des sciences', filiere: 'Informatique', niveau_etude: 'Master 1',
};
// Offres : pays et mode de travail (obligatoires)
// Lot Confiance : la rémunération est obligatoire (sauf bourse)
const LIEU = { pays: 'Guinée', mode_travail: 'sur_site', remuneration: 'a_negocier' };
const ent = {
  email: `entreprise.${t}@test.gn`, password: 'MotDePasse123', cgu: true,
  nom_entreprise: `Entreprise Test ${t}`, contact: `+224 6${String(t).slice(-8)}`,
  secteur_activite: 'Informatique', localisation: 'Kaloum', pays: 'Guinée', adresse_siege: 'Rue KA-020, Kaloum, Conakry',
  forme_juridique: 'sarl', rccm: `GN.TCC.2026.B.${String(t).slice(-5)}`, nif: `NIF${String(t).slice(-9)}`,
  resp_prenom: 'Awa', resp_nom: 'Camara', resp_fonction: 'Directrice RH',
  resp_email: `rh.${t}@test.gn`, resp_telephone: `+224 62${String(t).slice(-7)}`, resp_representant_legal: true,
};

console.log(`\nAPI testée : ${API}\n--- Routes publiques`);
check('Liste des offres (publique)', await call('GET', '/offre'), 200);
check('Compteur étudiants (public)', await call('GET', '/nombre-etudiants'), 200);
check('Liste étudiants SANS token -> refusé', await call('GET', '/etudiantliste'), 401);
check('Supprimer un user SANS token -> refusé', await call('DELETE', '/users/1'), 401);

console.log('--- Étudiant');
console.log('--- Inscription candidat : informations selon le profil');
// (limite : 10 inscriptions / minute par IP -> plusieurs erreurs contrôlées par appel)
const refus = check('Étudiant : sans conditions acceptées, sans université, niveau de diplômé, pays inconnu -> refusé', await call('POST', '/register/etudiant', {
  body: { ...etu, cgu: false, etablissement: '', niveau_etude: 'Licence', pays: 'Atlantide' } }), 400);
const troisErreurs = ['cgu', 'etablissement', 'niveau_etude', 'pays'].every((c) => refus.body?.[c]);
troisErreurs ? ok++ : ko++; console.log(`${troisErreurs ? '✅' : '❌'} Les quatre erreurs sont signalées (dont les conditions)`);
const dipl = { email: `diplome.${t}@test.gn`, password: 'MotDePasse123', cgu: true, type_profil: 'diplome', pays: "Côte d'Ivoire", prenom: 'Aïssata', nom: 'Camara', sexe: 'Féminin', date_naissance: '2003-05-12', telephone: '+221 77 000 00 00',
  niveau_etude: 'Master', domaine: 'Finance et comptabilité', annee_diplome: new Date().getFullYear() - 1 };
const refus2 = check('Diplômé : année future, moins de 15 ans, sans prénom -> refusé', await call('POST', '/register/etudiant', {
  body: { ...dipl, annee_diplome: new Date().getFullYear() + 1, date_naissance: `${new Date().getFullYear() - 10}-01-01`, prenom: '' } }), 400);
const erreurs2 = ['annee_diplome', 'date_naissance', 'prenom'].every((c) => refus2.body?.[c]);
erreurs2 ? ok++ : ko++; console.log(`${erreurs2 ? '✅' : '❌'} Année, âge minimum et prénom contrôlés`);
check('Inscription jeune diplômé (établissement facultatif)', await call('POST', '/register/etudiant', { body: dipl }), 201);
const pro = { email: `pro.${t}@test.gn`, password: 'MotDePasse123', cgu: true, type_profil: 'professionnel', pays: 'Cameroun', prenom: 'Aïssata', nom: 'Camara', sexe: 'Féminin', date_naissance: '2003-05-12', telephone: '+221 77 000 00 00',
  domaine: 'Informatique', poste: 'Développeur full stack', experience: '3-5' };
check('Inscription professionnel', await call('POST', '/register/etudiant', { body: pro }), 201);
check('Inscription étudiant', await call('POST', '/register/etudiant', { body: etu }), 201);
const sugg = check('Suggestions d\'universités (saisie libre)', await call('GET', `/public/etablissements?q=${encodeURIComponent('Cheikh Anta')}&pays=${encodeURIComponent('Sénégal')}`), 200);
const suggOk = sugg.body.etablissements?.includes(etu.etablissement);
suggOk ? ok++ : ko++; console.log(`${suggOk ? '✅' : '❌'} L'université saisie est proposée aux suivants`);
check('Suggestions : terme trop court -> refusé', await call('GET', '/public/etablissements?q=a'), 422);
const logEtu = await connecter('Connexion étudiant', etu);
const tEtu = logEtu.body.access_token;
check('Étudiant -> liste des étudiants (admin) refusé', await call('GET', '/etudiantliste', { token: tEtu }), 403);
check('Étudiant -> lire users/1 (IDOR) refusé', await call('GET', '/users/1', { token: tEtu }), 403);
check('Étudiant -> créer une offre refusé', await call('POST', '/offre', { token: tEtu, body: {} }), 403);

console.log('--- Entreprise : inscription KYC (pièces jointes, pas de connexion avant validation)');
// Limite de 10 inscriptions / minute par IP : les inscriptions candidat ci-dessus l'ont presque atteinte
remettreLimites();
const piecesSarl = { 'documents[rccm]': pdf(), 'documents[nif]': pdf(), 'documents[identite]': pdf() };
check('Inscription entreprise SARL sans RCCM -> refusée', await callForm('/register/entreprise', null, { ...ent, rccm: '', ...piecesSarl }), 422);
check('Inscription entreprise sans email du responsable -> refusée', await callForm('/register/entreprise', null, { ...ent, resp_email: '', ...piecesSarl }), 422);
check('Inscription entreprise sans pièces -> refusée', await callForm('/register/entreprise', null, ent), 422);
const sansIdentite = check('Inscription sans la pièce d\'identité -> refusée', await callForm('/register/entreprise', null, { ...ent, 'documents[rccm]': pdf(), 'documents[nif]': pdf() }), 422);
const msgIdentite = JSON.stringify(sansIdentite.body).includes('Pièce obligatoire');
msgIdentite ? ok++ : ko++; console.log(`${msgIdentite ? '✅' : '❌'} Message clair sur la pièce manquante`);
check('Inscription avec un fichier texte -> refusée', await callForm('/register/entreprise', null, { ...ent, ...piecesSarl, 'documents[nif]': texte() }), 422);
const regEnt = check('Inscription entreprise avec ses pièces (code envoyé)', await callForm('/register/entreprise', null, { ...ent, ...piecesSarl }), 201);
if (!regEnt.body?.access_token && regEnt.body?.challenge) { ok++; console.log('✅ Aucun jeton à l\'inscription'); }
else { ko++; console.log('❌', JSON.stringify(regEnt.body).slice(0, 200)); }
check('Inscription avec le même RCCM -> refusée', await callForm('/register/entreprise', null, { ...ent, email: `autre.${t}@test.gn`, contact: '+224 699999999', nif: 'NIFAUTRE1', ...piecesSarl }), 422);
const verifEnt = check('Vérification de l\'email entreprise (code)', await call('POST', '/login/otp/verifier', {
  body: { challenge: regEnt.body?.challenge, code: dernierCode(ent.email) } }), 200);
const transmis = !verifEnt.body?.access_token && verifEnt.body?.verification_entreprise === true && verifEnt.body?.statut_entreprise === 'en_cours';
transmis ? ok++ : ko++; console.log(`${transmis ? '✅' : '❌'} Email vérifié : dossier transmis à l'admin, aucun jeton`, transmis ? '' : JSON.stringify(verifEnt.body).slice(0, 200));
const refusEnCours = check('Connexion avant validation -> refusée', await call('POST', '/login', { body: { ...ent, espace: 'pro' } }), 403);
const msgEnCours = String(refusEnCours.body?.error ?? '').includes('en cours de vérification') && !refusEnCours.body?.challenge;
msgEnCours ? ok++ : ko++; console.log(`${msgEnCours ? '✅' : '❌'} Message « en cours de vérification », aucun code envoyé`);
check('Étudiant -> /pro/dossier refusé', await call('GET', '/pro/dossier', { token: tEtu }), 403);

console.log('--- Entreprise : activité informelle');
const info = { ...ent, email: `atelier.${t}@test.gn`, nom_entreprise: `Atelier Couture ${t}`, forme_juridique: 'informel', rccm: '', nif: '',
  // Décalé de l'entreprise de test (+224 6 + 8 chiffres) : les deux numéros ne sont jamais égaux
  contact: `+224 6${String(t + 50_000_000).slice(-8)}`, resp_email: `atelier.resp.${t}@test.gn` };
check('Activité informelle sans photo de l\'atelier -> refusée', await callForm('/register/entreprise', null, { ...info, 'documents[identite]': pdf() }), 422);
const regInfo = check('Activité informelle : sans RCCM ni NIF, avec identité et photo de l\'atelier', await callForm('/register/entreprise', null, {
  ...info, 'documents[identite]': pdf(), 'documents[atelier]': pdf() }), 201);

console.log('--- Admin : examen KYC');
const logAdm = await connecter('Connexion admin (back-office)', { email: ADMIN_EMAIL, password: ADMIN_PASSWORD, espace: 'admin' });
// Compte créé sans passer par l'inscription : conditions à accepter à la connexion
logAdm.body?.cgu_a_accepter === true ? ok++ : ko++; console.log(`${logAdm.body?.cgu_a_accepter === true ? '✅' : '❌'} Conditions à accepter signalées à la connexion`);
check('Accepter les conditions sans cocher -> refusé', await call('POST', '/compte/conditions', { token: logAdm.body.access_token, body: { cgu: false } }), 422);
check('Accepter les conditions', await call('POST', '/compte/conditions', { token: logAdm.body.access_token, body: { cgu: true } }), 200);
const tAdm = logAdm.body.access_token;
const liste = check('Admin -> liste des entreprises', await call('GET', '/entrepriseliste', { token: tAdm }), 200);
const userEnt = liste.body.liste_des_entreprises?.find((u) => u.email === ent.email);
const userInfo = liste.body.liste_des_entreprises?.find((u) => u.email === info.email);
check('Étudiant -> dossier KYC admin refusé', await call('GET', `/admin/entreprises/${userEnt?.id}/dossier`, { token: tEtu }), 403);
const dossierAdm = check('Admin -> dossier KYC', await call('GET', `/admin/entreprises/${userEnt?.id}/dossier`, { token: tAdm }), 200);
const obligatoires = (dossierAdm.body.pieces ?? []).filter((p) => p.obligatoire && p.document).map((p) => p.type).sort().join(',');
obligatoires === 'identite,nif,rccm' ? ok++ : ko++; console.log(`${obligatoires === 'identite,nif,rccm' ? '✅' : '❌'} Pièces SARL reçues avec l'inscription : ${obligatoires}`);
const paysOk = dossierAdm.body?.entreprise?.pays === 'Guinée';
paysOk ? ok++ : ko++; console.log(`${paysOk ? '✅' : '❌'} Pays du siège enregistré dans le dossier KYC`);
const dossierInfo = await call('GET', `/admin/entreprises/${userInfo?.id}/dossier`, { token: tAdm });
const piecesInfo = (dossierInfo.body.pieces ?? []).filter((p) => p.obligatoire).map((p) => p.type).sort().join(',');
piecesInfo === 'atelier,identite' ? ok++ : ko++; console.log(`${piecesInfo === 'atelier,identite' ? '✅' : '❌'} Pièces d'une activité informelle : ${piecesInfo}`);
check('Admin -> ouvrir une pièce', await call('GET', `/admin/entreprises/${userEnt?.id}/documents/nif`, { token: tAdm }), 200);
check('Admin -> valider avant vérification des pièces -> refusé', await call('PUT', `/validerentreprise/${userEnt?.id}`, { token: tAdm }), 422);
check('Admin -> « non conforme » sans commentaire -> refusé', await call('PUT', `/admin/entreprises/${userEnt?.id}/documents/nif`, { token: tAdm, body: { statut: 'non_conforme' } }), 422);
check('Admin -> NIF « non conforme »', await call('PUT', `/admin/entreprises/${userEnt?.id}/documents/nif`, { token: tAdm, body: { statut: 'non_conforme', commentaire: 'Document illisible' } }), 200);
const compl = check('Admin -> demander des compléments', await call('POST', `/admin/entreprises/${userEnt?.id}/completer`, { token: tAdm, body: { message: 'Merci de renvoyer un NIF lisible.' } }), 200);
if (compl.body?.email_envoye === true) { ok++; console.log('✅ Email « dossier à compléter » envoyé'); } else { ko++; console.log('❌', JSON.stringify(compl.body).slice(0, 200)); }

console.log('--- Entreprise : compléter son dossier avec le lien reçu par email');
const lienDossier = dernierLien(ent.email);
lienDossier ? ok++ : ko++; console.log(`${lienDossier ? '✅' : '❌'} Lien personnel envoyé par email`);
const refusCompl = check('Connexion pendant les compléments -> refusée', await call('POST', '/login', { body: { ...ent, espace: 'pro' } }), 403);
const msgCompl = String(refusCompl.body?.error ?? '').includes('à compléter');
msgCompl ? ok++ : ko++; console.log(`${msgCompl ? '✅' : '❌'} Message « dossier à compléter »`);
check('Lien inconnu -> 410', await call('GET', `/public/dossier/${'a'.repeat(48)}`), 410);
const dossierLien = check('Ouvrir son dossier avec le lien', await call('GET', `/public/dossier/${lienDossier}`), 200);
dossierLien.body?.entreprise?.statut === 'a_completer' ? ok++ : ko++; console.log(`${dossierLien.body?.entreprise?.statut === 'a_completer' ? '✅' : '❌'} Dossier « à compléter » ouvert sans connexion`);
const sansSecret = !JSON.stringify(dossierLien.body).includes('lien_dossier');
sansSecret ? ok++ : ko++; console.log(`${sansSecret ? '✅' : '❌'} L'empreinte du lien n'est jamais renvoyée`);
check('Lien : modifier ses informations', await call('PUT', `/public/dossier/${lienDossier}`, { body: { site_web: 'https://exemple.gn' } }), 200);
check('Lien : pays inconnu refusé', await call('PUT', `/public/dossier/${lienDossier}`, { body: { pays: 'Atlantide' } }), 422);
check('Lien : renvoyer le NIF', await callForm(`/public/dossier/${lienDossier}/documents/nif`, null, { fichier: pdf() }), 201);
check('Lien : revoir sa pièce', await call('GET', `/public/dossier/${lienDossier}/documents/nif`), 200);
const renvoi = check('Lien : envoyer le dossier complété', await call('POST', `/public/dossier/${lienDossier}/soumettre`), 200);
renvoi.body?.dossier?.entreprise?.statut === 'en_cours' ? ok++ : ko++; console.log(`${renvoi.body?.dossier?.entreprise?.statut === 'en_cours' ? '✅' : '❌'} Dossier de nouveau en cours d'examen`);
check('Lien déjà utilisé -> 410', await call('GET', `/public/dossier/${lienDossier}`), 410);
for (const type of ['rccm', 'nif', 'identite']) {
  check(`Admin -> pièce ${type} conforme`, await call('PUT', `/admin/entreprises/${userEnt?.id}/documents/${type}`, { token: tAdm, body: { statut: 'conforme' } }), 200);
}
const valid = check('Admin -> valider l\'entreprise', await call('PUT', `/validerentreprise/${userEnt?.id}`, { token: tAdm }), 200);
if (valid.body?.email_envoye === true) { ok++; console.log('✅ Email de validation (avec lien de connexion pro) envoyé'); } else { ko++; console.log('❌ email_envoye =', valid.body?.email_envoye); }
const histo = await call('GET', `/admin/entreprises/${userEnt?.id}/dossier`, { token: tAdm });
const actions = (histo.body.historique ?? []).map((h) => h.action);
const attendu = ['inscription', 'dossier_soumis', 'complements_demandes', 'dossier_resoumis', 'validee'].every((a) => actions.includes(a));
attendu ? ok++ : ko++; console.log(`${attendu ? '✅' : '❌'} Historique KYC : ${actions.join(', ')}`);
check('Admin -> fiche utilisateur', await call('GET', `/users/${userEnt?.id}`, { token: tAdm }), 200);

console.log('--- Entreprise refusée');
check('Admin -> refuser l\'activité informelle', await call('PUT', `/refuserentreprise/${userInfo?.id}`, { token: tAdm, body: { motif: 'Photo de l\'atelier illisible.' } }), 200);
const refusAnnule = check('Connexion d\'une entreprise refusée -> refusée', await call('POST', '/login', { body: { ...info, espace: 'pro' } }), 403);
const msgAnnule = String(refusAnnule.body?.error ?? '').includes('Photo de l\'atelier illisible');
msgAnnule ? ok++ : ko++; console.log(`${msgAnnule ? '✅' : '❌'} Motif du refus affiché à la connexion`);

console.log('--- Entreprise validée');
const logEnt = await connecter('Connexion entreprise validée (espace pro)', { ...ent, espace: 'pro' });

console.log('--- Portails de connexion (candidat / pro / back-office)');
const mauvaisPortail = check('Entreprise sur le portail candidat -> refusée', await call('POST', '/login', { body: ent }), 403);
if (mauvaisPortail.body?.espace_attendu === 'pro' && !mauvaisPortail.body?.challenge) { ok++; console.log('✅ Orientée vers l\'espace pro, aucun code envoyé'); } else { ko++; console.log('❌', JSON.stringify(mauvaisPortail.body)); }
// Second candidat : la limite de 5 tentatives / minute par compte vaut aussi pour les tests
const etu2 = { ...etu, email: `etudiant2.${t}@test.gn` };
await call('POST', '/register/etudiant', { body: etu2 });
check('Candidat sur l\'espace pro -> refusé', await call('POST', '/login', { body: { ...etu2, espace: 'pro' } }), 403);
check('Admin sur le portail candidat -> réponse neutre 401', await call('POST', '/login', { body: { email: ADMIN_EMAIL, password: ADMIN_PASSWORD } }), 401);
check('Candidat sur le back-office -> réponse neutre 401', await call('POST', '/login', { body: { ...etu2, espace: 'admin' } }), 401);
const tEnt = logEnt.body.access_token;
const today = new Date().toISOString().slice(0, 10);
const fin = new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10);
const offre = check('Créer une offre', await call('POST', '/offre', { token: tEnt, body: { ...LIEU,
  titre: `Stage développeur ${t}`, description: 'Stage de test', duree: '3 mois',
  location: 'Conakry', date_debut: today, date_fin: today,
} }), 201);
const offreId = offre.body.offre?.id;
check('Voir sa propre offre', await call('GET', `/offre/${offreId}`, { token: tEnt }), 200);
check('Entreprise -> messages admin refusé', await call('GET', '/messages', { token: tEnt }), 403);

console.log('--- Candidature (lot 2 : CV en PDF)');
const lettre = 'Madame, Monsieur, je souhaite vivement rejoindre votre équipe pour ce stage.';
check('Étudiant postule avec un fichier .txt -> refusé', await callForm('/postuler', tEtu, {
  offre_id: String(offreId), lettre_motivation: lettre,
  cv: { blob: new Blob(['texte'], { type: 'text/plain' }), nom: 'cv.txt' },
}), 422);
check('Étudiant postule avec un CV en texte (JSON) -> refusé (lot 3)', await call('POST', '/postuler', { token: tEtu, body: {
  offre_id: offreId, lettre_motivation: lettre, cv: 'mon-cv.pdf',
} }), 422);
const sansLettre = check('Postuler sans lettre (ni texte ni PDF) -> refusé', await callForm('/postuler', tEtu, {
  offre_id: String(offreId), cv: pdf(),
}), 422);
const msgLettre = String(sansLettre.body?.message ?? '').includes('joignez-la en PDF');
msgLettre ? ok++ : ko++; console.log(`${msgLettre ? '✅' : '❌'} Message « écrivez votre lettre ou joignez-la en PDF »`);
check('Lettre jointe dans un autre format que PDF -> refusée', await callForm('/postuler', tEtu, {
  offre_id: String(offreId), cv: pdf(), lettre: { blob: new Blob(['texte'], { type: 'text/plain' }), nom: 'lettre.txt' },
}), 422);
const cand = check('Étudiant postule avec un CV PDF', await callForm('/postuler', tEtu, {
  offre_id: String(offreId), lettre_motivation: lettre, cv: pdf(),
}), 201);
const candId = cand.body.candidature?.id;
if (cand.body.candidature?.cv_est_fichier === true && cand.body.candidature?.status === 'en_attente') {
  ok++; console.log('✅ CV stocké comme fichier, statut "en_attente"');
} else { ko++; console.log('❌ CV/statut inattendu :', JSON.stringify(cand.body.candidature)); }
check('Étudiant -> postuler 2 fois refusé', await callForm('/postuler', tEtu, {
  offre_id: String(offreId), lettre_motivation: lettre, cv: pdf(),
}), 409);
check('Étudiant -> voir SA candidature', await call('GET', `/show-candidature/${candId}`, { token: tEtu }), 200);
check('Lettre écrite : aucun fichier de lettre à télécharger', await call('GET', `/candidature/${candId}/lettre`, { token: tEtu }), 404);
check('Étudiant -> mes candidatures', await call('GET', '/mes-candidatures', { token: tEtu }), 200);
check('Étudiant -> modifier sa lettre (en attente)', await call('PUT', `/candidature/${candId}`, { token: tEtu, body: {
  lettre_motivation: lettre + ' (version corrigée)',
} }), 200);
check('Étudiant -> accepter sa candidature refusé', await call('PUT', `/validercandidatures/${candId}`, { token: tEtu }), 403);
const recues = check('Entreprise -> candidatures reçues', await call('GET', '/candidature', { token: tEnt }), 200);
const pEnt = recues.body?.[0]?.user?.profile ?? {};
const masque = pEnt.prenom && !('sexe' in pEnt) && !('date_naissance' in pEnt);
masque ? ok++ : ko++; console.log(`${masque ? '✅' : '❌'} Genre et date de naissance cachés à l'entreprise (liste)`);
const parOffre = await call('GET', `/offrescandidature/${offreId}`, { token: tEnt });
const pOffre = parOffre.body?.candidatures?.[0]?.user?.profile ?? {};
const masque2 = pOffre.prenom && !('sexe' in pOffre) && !('date_naissance' in pOffre);
masque2 ? ok++ : ko++; console.log(`${masque2 ? '✅' : '❌'} … et dans les candidatures d'une offre`);
const fiche1 = await call('GET', `/show-candidature/${candId}`, { token: tEnt });
const pFiche = JSON.stringify(fiche1.body);
const masque3 = fiche1.status === 200 && !pFiche.includes('date_naissance') && !pFiche.includes('"sexe"');
masque3 ? ok++ : ko++; console.log(`${masque3 ? '✅' : '❌'} … et dans le détail d'une candidature`);
const dl = await fetch(`${API}/candidature/${candId}/cv`, { headers: { Authorization: `Bearer ${tEnt}` } });
check('Entreprise -> télécharger le CV PDF', { status: dl.status, body: dl.headers.get('content-type') }, 200);
console.log('--- Pas d\'acceptation sans entretien');
const sansEntretien = check('Accepter sans entretien -> refusé', await call('PUT', `/validercandidatures/${candId}`, { token: tEnt }), 422);
const msgSans = String(sansEntretien.body?.message ?? '').includes('Programmez d\'abord un entretien');
msgSans ? ok++ : ko++; console.log(`${msgSans ? '✅' : '❌'} Message « programmez d'abord un entretien »`);
const demain = new Date(Date.now() + 86400000).toISOString().slice(0, 10);
check('Programmer l\'entretien', await call('PUT', `/candidature/${candId}/statut`, { token: tEnt, body: {
  status: 'entretien', date_entretien: `${demain} 10:00`, lieu_entretien: 'Siège, Kaloum' } }), 200);
// Lot 6.2 : entretien en ligne (lien https), fichier calendrier, réponse de la personne candidate
check('Entretien en ligne avec un lien http -> refusé', await call('PUT', `/candidature/${candId}/statut`, { token: tEnt, body: {
  status: 'entretien', date_entretien: `${demain} 10:00`, mode_entretien: 'lien', lien_entretien: 'http://meet.exemple.com/x' } }), 422);
check('Entretien en ligne (lien https, 45 min)', await call('PUT', `/candidature/${candId}/statut`, { token: tEnt, body: {
  status: 'entretien', date_entretien: `${demain} 10:00`, mode_entretien: 'lien', lien_entretien: 'https://meet.exemple.com/x', duree_entretien: 45 } }), 200);
{
  const ics = await fetch(`${API}/candidature/${candId}/entretien.ics`, { headers: { Authorization: `Bearer ${tEtu}` } });
  const texte = await ics.text();
  const bon = ics.status === 200 && texte.includes('BEGIN:VCALENDAR') && texte.includes('URL:https://meet.exemple.com/x');
  bon ? ok++ : ko++; console.log(`${bon ? '✅' : '❌'} Fichier calendrier de l'entretien (candidat)`);
}
check('Candidat -> autre créneau sans disponibilités refusé', await call('PUT', `/candidature/${candId}/entretien/reponse`, { token: tEtu, body: { reponse: 'autre_creneau' } }), 422);
check('Candidat -> confirmer sa présence', await call('PUT', `/candidature/${candId}/entretien/reponse`, { token: tEtu, body: { reponse: 'confirme' } }), 200);
check('Entreprise -> répondre à la place du candidat refusé', await call('PUT', `/candidature/${candId}/entretien/reponse`, { token: tEnt, body: { reponse: 'confirme' } }), 403);

// Lot 6.3 : visio NimbaJobs (serveur LiveKit absent ici) et webhook signé
check('Entretien en visio sans serveur configuré -> refusé', await call('PUT', `/candidature/${candId}/statut`, { token: tEnt, body: {
  status: 'entretien', date_entretien: `${demain} 10:00`, mode_entretien: 'visio' } }), 422);
check('Page visio d\'un entretien en ligne (lien) -> introuvable', await call('GET', `/candidature/${candId}/visio`, { token: tEtu }), 404);
check('Webhook LiveKit sans signature -> refusé', await call('POST', '/livekit/webhook', { body: { event: 'room_finished', room: { name: 'entretien-1' } } }), 401);
const avantEntretien = check('Accepter avant l\'heure de l\'entretien -> refusé', await call('PUT', `/validercandidatures/${candId}`, { token: tEnt }), 422);
const msgAvant = String(avantEntretien.body?.message ?? '').includes('après l\'entretien du');
msgAvant ? ok++ : ko++; console.log(`${msgAvant ? '✅' : '❌'} Message avec la date de l'entretien`);
adminDeTestArgs(['entretien-passe', String(candId)]);
check('Entreprise -> accepter la candidature après l\'entretien', await call('PUT', `/validercandidatures/${candId}`, { token: tEnt }), 200);
const nbVal = check('Compteur "validées" de l\'entreprise', await call('GET', '/entreprise/me/candidatures/validees/count', { token: tEnt }), 200);
if (nbVal.body.candidatures_validees === 1) { ok++; console.log('✅ Compteur validées = 1 (était toujours 0 avant)'); }
else { ko++; console.log('❌ Compteur validées =', nbVal.body.candidatures_validees); }
check('Compteur offres (/entrepriseoffre, plantait avant)', await call('GET', '/entrepriseoffre', { token: tEnt }), 200);
check('Étudiant -> modifier une candidature déjà acceptée refusé', await call('PUT', `/candidature/${candId}`, { token: tEtu, body: {
  lettre_motivation: lettre,
} }), 422);
const ficheAdm = check('Admin -> voir la candidature', await call('GET', `/show-candidature/${candId}`, { token: tAdm }), 200);
const admVoit = JSON.stringify(ficheAdm.body).includes('date_naissance');
admVoit ? ok++ : ko++; console.log(`${admVoit ? '✅' : '❌'} L'admin voit la date de naissance`);

console.log('--- Offre expirée (lot 2 : statut calculé avec date_fin)');
const offreExp = check('Créer une offre déjà terminée', await call('POST', '/offre', { token: tEnt, body: { ...LIEU,
  titre: `Stage expiré ${t}`, description: 'Ancienne offre', duree: '1 mois',
  location: 'Kindia', date_debut: '2025-01-01', date_fin: '2025-02-01',
} }), 201);
if (offreExp.body.offre?.statut === 'expire') { ok++; console.log('✅ Statut "expire" calculé depuis date_fin'); }
else { ko++; console.log('❌ Statut =', offreExp.body.offre?.statut); }
check('Postuler à une offre expirée -> refusé', await callForm('/postuler', tEtu, {
  offre_id: String(offreExp.body.offre?.id), lettre_motivation: lettre, cv: pdf(),
}), 422);

console.log('--- Lot 4 : espace entreprise / admin');
const mes = check('Entreprise -> ses offres (/entreprise/me/offres)', await call('GET', '/entreprise/me/offres', { token: tEnt }), 200);
if (Array.isArray(mes.body) && mes.body.length === 2 && mes.body.every((o) => 'candidatures_count' in o)) {
  ok++; console.log('✅ Uniquement ses 2 offres, avec le nombre de candidatures');
} else { ko++; console.log('❌ Offres renvoyées :', JSON.stringify(mes.body).slice(0, 200)); }
check('Étudiant -> /entreprise/me/offres refusé', await call('GET', '/entreprise/me/offres', { token: tEtu }), 403);

console.log('--- Lot 3.1 : base premium (3 offres gratuites, crédits, pass)');
{
  const corpsLim = (n) => ({ ...LIEU, titre: `Offre limite ${n} ${t}`, description: 'Offre pour tester la limite', duree: '1 mois', location: 'Conakry', date_debut: today, date_fin: fin });
  const idsLim = [];
  for (const n of [1, 2]) idsLim.push((await call('POST', '/offre', { token: tEnt, body: corpsLim(n) })).body?.offre?.id);
  const lim = check('4e offre ouverte avec l\'offre Gratuite -> refusée', await call('POST', '/offre', { token: tEnt, body: corpsLim(3) }), 422);
  lim.body?.code === 'limite_offres' ? ok++ : ko++; console.log(`${lim.body?.code === 'limite_offres' ? '✅' : '❌'} Code « limite_offres » (3 offres ouvertes)`);
  check('Admin -> offrir 2 crédits', await call('POST', `/admin/entreprises/${userEnt?.id}/credits`, { token: tAdm, body: { quantite: 2, motif: 'Crédits de test' } }), 200);
  const conf = check('Avec des crédits : confirmation demandée', await call('POST', '/offre', { token: tEnt, body: corpsLim(3) }), 422);
  conf.body?.code === 'credit_a_confirmer' ? ok++ : ko++; console.log(`${conf.body?.code === 'credit_a_confirmer' ? '✅' : '❌'} Code « credit_a_confirmer »`);
  const avecCredit = check('Publier avec 1 crédit', await call('POST', '/offre', { token: tEnt, body: { ...corpsLim(3), utiliser_credit: true } }), 201);
  idsLim.push(avecCredit.body?.offre?.id);
  const etat = check('Entreprise -> mon abonnement', await call('GET', '/entreprise/me/abonnement', { token: tEnt }), 200);
  const etatOk = etat.body?.formule === 'gratuit' && etat.body?.credits?.solde === 1 && etat.body?.limite_gratuite === 3;
  etatOk ? ok++ : ko++; console.log(`${etatOk ? '✅' : '❌'} Gratuit, 1 crédit restant, limite de 3`);

  check('Admin -> régler les tarifs', await call('PUT', '/parametres', { token: tAdm, body: { prix_pro_12: 1000000, packs_credits: [{ credits: 5, prix: 100000 }] } }), 200);
  check('Pass Entreprise 6 mois sans tarif -> refusé', await call('POST', '/entreprise/me/demandes', { token: tEnt, body: { objet: 'pass', formule: 'entreprise', duree_mois: 6 } }), 422);
  const dem = check('Demander le Pass Pro 12 mois', await call('POST', '/entreprise/me/demandes', { token: tEnt, body: { objet: 'pass', formule: 'pro', duree_mois: 12 } }), 201);
  const ref = dem.body?.demande?.reference;
  /^NJ-[2-9A-HJ-NP-Z]{5}$/.test(ref ?? '') ? ok++ : ko++; console.log(`${/^NJ-/.test(ref ?? '') ? '✅' : '❌'} Référence de paiement ${ref}`);
  check('Étudiant -> demander un pass refusé', await call('POST', '/entreprise/me/demandes', { token: tEtu, body: { objet: 'credits', credits: 5 } }), 403);
  check('Déclarer le paiement sans numéro -> refusé', await call('POST', `/entreprise/me/demandes/${dem.body?.demande?.id}/paiement`, { token: tEnt, body: { operateur: 'orange' } }), 422);
  check('Déclarer le paiement (J\'ai payé)', await call('POST', `/entreprise/me/demandes/${dem.body?.demande?.id}/paiement`, { token: tEnt, body: { operateur: 'orange', numero_transaction: 'MP261225.0001.T' } }), 200);
  const aVerifier = check('Admin -> demandes à vérifier', await call('GET', '/admin/abonnements?onglet=demandes', { token: tAdm }), 200);
  const trouvee = (aVerifier.body?.lignes ?? []).some((d) => d.reference === ref && d.statut === 'a_verifier');
  trouvee ? ok++ : ko++; console.log(`${trouvee ? '✅' : '❌'} La demande attend la vérification de l'admin`);
  check('Entreprise -> valider sa propre demande refusé', await call('POST', `/admin/demandes/${dem.body?.demande?.id}/valider`, { token: tEnt }), 403);
  check('Admin -> valider le paiement', await call('POST', `/admin/demandes/${dem.body?.demande?.id}/valider`, { token: tAdm }), 200);
  const pro = await call('GET', '/entreprise/me/abonnement', { token: tEnt });
  pro.body?.formule === 'pro' ? ok++ : ko++; console.log(`${pro.body?.formule === 'pro' ? '✅' : '❌'} Pass Pro actif (offres illimitées)`);
  check('Pass Pro : 5e offre sans crédit', await call('POST', '/offre', { token: tEnt, body: corpsLim(4) }), 201);
  const fiche = check('Admin -> fiche abonnement et journal', await call('GET', `/admin/entreprises/${userEnt?.id}/abonnement`, { token: tAdm }), 200);
  const journalOk = (fiche.body?.journal ?? []).some((j) => j.action === 'demande_validee');
  journalOk ? ok++ : ko++; console.log(`${journalOk ? '✅' : '❌'} Journal : validation inscrite`);
  const derniere = (await call('GET', '/entreprise/me/offres', { token: tEnt })).body?.find((o) => o.titre === corpsLim(4).titre)?.id;
  for (const id of [...idsLim, derniere].filter(Boolean)) await call('DELETE', `/offre/${id}`, { token: tEnt });
}

console.log('--- Lot 4.1 : membres et rôles');
{
  const emailMembre = `membre.${t}@test.gn`;
  check('Étudiant -> inviter un membre refusé', await call('POST', '/entreprise/me/membres', { token: tEtu, body: { email: emailMembre, prenom: 'Awa', nom: 'Bah', role: 'recruteur' } }), 403);
  check('Inviter un membre : email invalide refusé', await call('POST', '/entreprise/me/membres', { token: tEnt, body: { email: 'pas-un-email', prenom: 'Awa', nom: 'Bah', role: 'recruteur' } }), 422);
  check('Inviter un membre (Recruteur)', await call('POST', '/entreprise/me/membres', { token: tEnt, body: { email: emailMembre, prenom: 'Awa', nom: 'Bah', role: 'recruteur' } }), 201);
  const jeton = dernierLienInvitation(emailMembre);
  const invit = check('Lien d\'invitation (sans connexion)', await call('GET', `/public/invitations/${jeton}`), 200);
  invit.body?.libelle_role === 'Recruteur' ? ok++ : ko++; console.log(`${invit.body?.libelle_role === 'Recruteur' ? '✅' : '❌'} Invitation : rôle Recruteur`);
  check('Accepter sans mot de passe -> refusé', await call('POST', `/public/invitations/${jeton}`, { body: { cgu: true } }), 422);
  check('Accepter l\'invitation (mot de passe choisi)', await call('POST', `/public/invitations/${jeton}`, { body: { password: 'MotDePasse123', password_confirmation: 'MotDePasse123', cgu: true } }), 200);
  check('Lien déjà utilisé -> plus valable', await call('GET', `/public/invitations/${jeton}`), 410);
  const cxMembre = await connecter('Membre -> connexion', { email: emailMembre, password: 'MotDePasse123', espace: 'pro' });
  const tMembre = cxMembre.body?.access_token;
  cxMembre.body?.droits?.role === 'recruteur' ? ok++ : ko++; console.log(`${cxMembre.body?.droits?.role === 'recruteur' ? '✅' : '❌'} Connexion : droits du Recruteur`);
  check('Membre -> voir les offres de l\'entreprise', await call('GET', '/entreprise/me/offres', { token: tMembre }), 200);
  check('Recruteur -> abonnement refusé', await call('GET', '/entreprise/me/abonnement', { token: tMembre }), 403);
  check('Recruteur -> page Membres refusée', await call('GET', '/entreprise/me/membres', { token: tMembre }), 403);
  const liste = check('Propriétaire -> page Membres', await call('GET', '/entreprise/me/membres', { token: tEnt }), 200);
  const idMembre = (liste.body?.membres ?? []).find((m) => m.email === emailMembre)?.id;
  check('Retirer le membre', await call('POST', `/entreprise/me/membres/${idMembre}/retirer`, { token: tEnt }), 200);
  const coupe = check('Membre retiré -> accès coupé tout de suite', await call('GET', '/entreprise/me/offres', { token: tMembre }), 403);
  coupe.body?.acces_retire ? ok++ : ko++; console.log(`${coupe.body?.acces_retire ? '✅' : '❌'} Réponse « accès retiré »`);
  check('Membre retiré -> connexion refusée', await call('POST', '/login', { body: { email: emailMembre, password: 'MotDePasse123', espace: 'pro' } }), 403);
}

console.log('--- Lot 4.2 : rôles personnalisés');
{
  check('Étudiant -> créer un rôle refusé', await call('POST', '/entreprise/me/roles', { token: tEtu, body: { nom: 'Rôle', permissions: ['offres'] } }), 403);
  check('Créer un rôle sans permission -> refusé', await call('POST', '/entreprise/me/roles', { token: tEnt, body: { nom: `Vide ${t}`, permissions: [] } }), 422);
  check('Créer un rôle au nom réservé -> refusé', await call('POST', '/entreprise/me/roles', { token: tEnt, body: { nom: 'Recruteur', permissions: ['offres'] } }), 422);
  const cree = check('Créer le rôle « Chargé RH » (Décider)', await call('POST', '/entreprise/me/roles', { token: tEnt, body: { nom: `Chargé RH ${t}`, permissions: ['decider'] } }), 201);
  const role = (cree.body?.roles ?? []).find((r) => r.personnalise && r.libelle === `Chargé RH ${t}`);
  const lie = JSON.stringify(role?.permissions) === JSON.stringify(['candidatures', 'decider']);
  lie ? ok++ : ko++; console.log(`${lie ? '✅' : '❌'} « Décider » coche aussi « Voir les candidatures »`);
  const emailRh = `rh.${t}@test.gn`;
  check('Inviter un membre avec le rôle personnalisé', await call('POST', '/entreprise/me/membres', { token: tEnt, body: { email: emailRh, prenom: 'Mariama', nom: 'Sow', role: role?.valeur } }), 201);
  const jeton = dernierLienInvitation(emailRh);
  check('Accepter l\'invitation', await call('POST', `/public/invitations/${jeton}`, { body: { password: 'MotDePasse123', password_confirmation: 'MotDePasse123', cgu: true } }), 200);
  const cx = await connecter('Membre (rôle personnalisé) -> connexion', { email: emailRh, password: 'MotDePasse123', espace: 'pro' });
  const tRh = cx.body?.access_token;
  cx.body?.droits?.libelle_role === `Chargé RH ${t}` ? ok++ : ko++; console.log(`${cx.body?.droits?.libelle_role === `Chargé RH ${t}` ? '✅' : '❌'} Connexion : libellé du rôle personnalisé`);
  check('Rôle sans « offres » -> publier refusé', await call('POST', '/offre', { token: tRh, body: { titre: 'Essai' } }), 403);
  check('Supprimer un rôle encore donné -> refusé', await call('DELETE', `/entreprise/me/roles/${role?.id}`, { token: tEnt }), 422);
  check('Modifier le rôle (ajout « offres »)', await call('PUT', `/entreprise/me/roles/${role?.id}`, { token: tEnt, body: { nom: `Chargé RH ${t}`, permissions: ['decider', 'offres'] } }), 200);
  const droits = (await call('GET', '/entreprise/me/droits', { token: tRh })).body;
  droits?.permissions?.includes('offres') ? ok++ : ko++; console.log(`${droits?.permissions?.includes('offres') ? '✅' : '❌'} Modification appliquée tout de suite`);
  const idRh = ((await call('GET', '/entreprise/me/membres', { token: tEnt })).body?.membres ?? []).find((m) => m.email === emailRh)?.id;
  check('Retirer le membre', await call('POST', `/entreprise/me/membres/${idRh}/retirer`, { token: tEnt }), 200);
  check('Supprimer le rôle (plus donné)', await call('DELETE', `/entreprise/me/roles/${role?.id}`, { token: tEnt }), 200);
}

console.log('--- Lot 5.1 : historique d\'activité');
{
  check('Étudiant -> historique refusé', await call('GET', '/entreprise/me/historique', { token: tEtu }), 403);
  const h = check('Propriétaire -> historique', await call('GET', '/entreprise/me/historique', { token: tEnt }), 200);
  const actions = (h.body?.lignes ?? []).map((l) => l.action);
  const attendues = ['role_supprime', 'membre_retire', 'role_modifie', 'membre_arrive', 'membre_invite', 'role_cree', 'connexion'];
  const toutes = attendues.every((a) => actions.includes(a));
  toutes ? ok++ : ko++; console.log(`${toutes ? '✅' : '❌'} Actions de l'équipe et connexions notées`, toutes ? '' : JSON.stringify(actions.slice(0, 15)));
  const premiere = h.body?.lignes?.[0];
  const avecPersonne = premiere?.action === 'role_supprime' && premiere?.auteur?.role === 'Propriétaire' && premiere?.objet === `Chargé RH ${t}`;
  avecPersonne ? ok++ : ko++; console.log(`${avecPersonne ? '✅' : '❌'} Dernière ligne : rôle supprimé par le propriétaire`);
  const equipe = check('Historique filtré (type Équipe)', await call('GET', '/entreprise/me/historique?type=equipe', { token: tEnt }), 200);
  const filtre = (equipe.body?.lignes ?? []).length > 0 && equipe.body.lignes.every((l) => l.categorie === 'equipe');
  filtre ? ok++ : ko++; console.log(`${filtre ? '✅' : '❌'} Filtre par type`);
  check('Historique : type inconnu refusé', await call('GET', '/entreprise/me/historique?type=inconnu', { token: tEnt }), 422);
  check('Historique : aucune route de suppression', await call('DELETE', '/entreprise/me/historique', { token: tEnt }), 405);
}

console.log('--- Lot 5.2 : historique (formule, export, contrôle admin)');
{
  const h = (await call('GET', '/entreprise/me/historique', { token: tEnt })).body ?? {};
  const champs = 'limite_jours' in h && 'lignes_masquees' in h && typeof h.export_possible === 'boolean';
  champs ? ok++ : ko++; console.log(`${champs ? '✅' : '❌'} Historique : limite selon la formule et export indiqués`);
  const exp = await call('GET', '/entreprise/me/historique/export', { token: tEnt });
  const attendu = h.export_possible ? 200 : 403;
  check(`Export CSV (${h.export_possible ? 'Pass' : 'Gratuit : refusé'})`, exp, attendu);
  if (h.export_possible) {
    const csv = typeof exp.body === 'string' && exp.body.replace(/^\uFEFF/, '').startsWith('Date;Heure;Personne');
    csv ? ok++ : ko++; console.log(`${csv ? '✅' : '❌'} Export : en-têtes CSV`);
  }
  check('Export : plus d\'un an refusé', await call('GET', '/entreprise/me/historique/export?du=2025-01-01&au=2026-06-30', { token: tEnt }), h.export_possible ? 422 : 403);
  check('Entreprise -> contrôle admin refusé', await call('GET', `/admin/entreprises/${userEnt?.id}/historique/verifier`, { token: tEnt }), 403);
  check('Admin -> historique de l\'entreprise', await call('GET', `/admin/entreprises/${userEnt?.id}/historique`, { token: tAdm }), 200);
  const v = check('Admin -> vérifier l\'intégrité', await call('GET', `/admin/entreprises/${userEnt?.id}/historique/verifier`, { token: tAdm }), 200);
  const intacte = v.body?.intacte === true && v.body?.lignes_verifiees > 0;
  intacte ? ok++ : ko++; console.log(`${intacte ? '✅' : '❌'} Chaîne intacte (${v.body?.lignes_verifiees} lignes)`);
}

console.log('--- Nos formules : tarifs publics');
{
  const tarifs = check('Tarifs publics (sans connexion)', await call('GET', '/public/tarifs'), 200);
  const sansNumeros = Array.isArray(tarifs.body?.formules) && tarifs.body.formules.length === 3 && !('paiement' in (tarifs.body ?? {}));
  sansNumeros ? ok++ : ko++; console.log(`${sansNumeros ? '✅' : '❌'} 3 formules, sans numéros de paiement`);
}

console.log('--- Lot 6.1 : notes internes et modèles de messages');
{
  const note = check('Entreprise -> ajouter une note interne', await call('POST', `/candidature/${candId}/notes`, { token: tEnt, body: { texte: 'Note de test e2e' } }), 201);
  check('Étudiant -> notes internes refusées', await call('GET', `/candidature/${candId}/notes`, { token: tEtu }), 403);
  const notes = check('Entreprise -> lire les notes', await call('GET', `/candidature/${candId}/notes`, { token: tEnt }), 200);
  const trouvee = (notes.body?.notes ?? []).some((n) => n.id === note.body?.note?.id && n.modifiable === true);
  trouvee ? ok++ : ko++; console.log(`${trouvee ? '✅' : '❌'} Note visible et modifiable par son auteur`);
  const mesCand = JSON.stringify((await call('GET', '/candidature', { token: tEtu })).body ?? '');
  !mesCand.includes('Note de test e2e') ? ok++ : ko++; console.log(`${!mesCand.includes('Note de test e2e') ? '✅' : '❌'} Note absente des candidatures de la personne candidate`);
  if (note.body?.note?.id) check('Entreprise -> retirer sa note (15 min)', await call('DELETE', `/notes-candidature/${note.body.note.id}`, { token: tEnt }), 200);
  const modele = check('Entreprise -> créer un modèle de message', await call('POST', '/entreprise/me/modeles-messages', { token: tEnt, body: {
    nom: `Refus ${t}`, statut: 'refusee', texte: 'Bonjour {prenom}, merci pour « {offre} ».' } }), 201);
  check('Modèle avec une variable inconnue -> refusé', await call('POST', '/entreprise/me/modeles-messages', { token: tEnt, body: {
    nom: `Mauvais ${t}`, statut: 'refusee', texte: 'Bonjour {nom}' } }), 422);
  if (modele.body?.modele?.id) check('Entreprise -> supprimer le modèle', await call('DELETE', `/entreprise/me/modeles-messages/${modele.body.modele.id}`, { token: tEnt }), 200);
}

console.log('--- Lot 3.2 : mise en avant « À la une »');
{
  const corpsUne = { ...LIEU, titre: `Offre à la une ${t}`, description: 'Offre pour tester la mise en avant', duree: '1 mois', location: 'Conakry', date_debut: today, date_fin: fin };
  const idUne = (await call('POST', '/offre', { token: tEnt, body: corpsUne })).body?.offre?.id;
  const avant = (await call('GET', '/entreprise/me/a-la-une', { token: tEnt })).body;
  check('Étudiant -> mettre une offre à la une refusé', await call('POST', `/entreprise/me/offres/${idUne}/a-la-une`, { token: tEtu }), 403);
  const une = check('Mettre l\'offre à la une (2 crédits)', await call('POST', `/entreprise/me/offres/${idUne}/a-la-une`, { token: tEnt }), 201);
  const pris = une.body?.offre?.a_la_une === true && une.body?.solde_credits === avant?.solde_credits - 2;
  pris ? ok++ : ko++; console.log(`${pris ? '✅' : '❌'} Badge « À la une » et 2 crédits utilisés`);
  const liste = (await call('GET', '/offre')).body ?? [];
  liste[0]?.id === idUne ? ok++ : ko++; console.log(`${liste[0]?.id === idUne ? '✅' : '❌'} L'offre à la une est en tête de la liste`);
  check('Remettre à la une une offre déjà à la une -> refusé', await call('POST', `/entreprise/me/offres/${idUne}/a-la-une`, { token: tEnt }), 422);
  check('Entreprise -> retirer de la une (admin) refusé', await call('POST', `/admin/offres/${idUne}/retirer-une`, { token: tEnt, body: { motif: 'Essai de retrait' } }), 403);
  check('Admin -> retirer de la une, crédits rendus', await call('POST', `/admin/offres/${idUne}/retirer-une`, { token: tAdm, body: { motif: 'Essai de retrait' } }), 200);
  const apres = (await call('GET', '/entreprise/me/a-la-une', { token: tEnt })).body;
  const rendu = apres?.solde_credits === avant?.solde_credits && apres?.places_prises === avant?.places_prises;
  rendu ? ok++ : ko++; console.log(`${rendu ? '✅' : '❌'} Crédits rendus et place libérée`);
  if (idUne) await call('DELETE', `/offre/${idUne}`, { token: tEnt });
}
check('Entreprise -> modifier ses paramètres', await call('POST', '/entreprise/parametre', { token: tEnt, body: {
  nom_entreprise: ent.nom_entreprise + ' SARL', localisation: 'Kaloum', linkedin: 'https://linkedin.com/company/test',
} }), 200);
check('Entreprise -> lien LinkedIn invalide refusé', await call('POST', '/entreprise/parametre', { token: tEnt, body: {
  linkedin: 'pas-un-lien',
} }), 422);
const param = check('Entreprise -> lire ses paramètres (avec email)', await call('GET', '/entreprise/parame', { token: tEnt }), 200);
if (param.body.email === ent.email && param.body.nom_entreprise.endsWith('SARL')) { ok++; console.log('✅ Paramètres enregistrés + email joint'); }
else { ko++; console.log('❌ Paramètres :', JSON.stringify(param.body).slice(0, 200)); }
const listeEnt = check('Admin -> liste entreprises avec statut', await call('GET', '/entrepriseliste', { token: tAdm }), 200);
const fiche = listeEnt.body.liste_des_entreprises?.find((u) => u.email === ent.email);
if (fiche?.entreprise?.statut === 'valider') { ok++; console.log('✅ Le statut de validation est renvoyé'); }
else { ko++; console.log('❌ Statut manquant :', JSON.stringify(fiche)); }

console.log('--- Profil (lot 2 : téléphone au format +224)');
check('Modifier le profil créé à l\'inscription', await call('PUT', '/profile', { token: tEtu, body: {
  nom: 'Camara', prenom: 'Aïssata', pays: 'Sénégal', niveau_etude: 'Licence 3', filiere: 'Génie informatique',
  faculte: 'Faculté des sciences', etablissement: 'Université Cheikh Anta Diop', sexe: 'Féminin', date_naissance: '2003-05-12', telephone: '+224 620 00 00 00',
} }), 200);
check('Profil : modifier un seul champ avec une valeur invalide -> refusé', await call('PUT', '/profile', { token: tEtu, body: { niveau_etude: 'Bac' } }), 422);
check('Profil : genre invalide -> refusé', await call('PUT', '/profile', { token: tEtu, body: { sexe: 'X' } }), 422);
const prof = check('Lire le profil', await call('GET', '/profile', { token: tEtu }), 200);

console.log('--- Générateur de CV');
{
  const vide = await call('GET', '/cv', { token: tEtu });
  check('CV : sections vides au départ', vide, 200);
  check('CV : refusé à une entreprise', await call('GET', '/cv', { token: tEnt }), 403);
  const contenu = {
    experiences: [{ poste: 'Stagiaire développeur', structure: 'Kaloum Digital', lieu: 'Conakry', debut: '2026-08', fin: '2026-10', en_cours: false,
      description: 'API Laravel <script>alert(1)</script>' }],
    formations: [{ diplome: 'Licence Génie Informatique', etablissement: 'IST Mamou', debut: 2022, fin: 2026 }],
    langues: [{ langue: 'Français', niveau: 'Courant' }],
    liens: { github: 'https://github.com/exemple' },
    cv_modele: 'moderne',
  };
  check('CV : date invalide refusée', await call('PUT', '/cv', { token: tEtu, body: { ...contenu, experiences: [{ ...contenu.experiences[0], debut: 'août' }] } }), 422);
  check('CV : lien non web refusé', await call('PUT', '/cv', { token: tEtu, body: { ...contenu, liens: { github: 'javascript:alert(1)' } } }), 422);
  check('CV : sections enregistrées', await call('PUT', '/cv', { token: tEtu, body: contenu }), 200);
  const relu = await call('GET', '/cv', { token: tEtu });
  const bienRelu = relu.body?.experiences?.[0]?.structure === 'Kaloum Digital' && relu.body?.cv_modele === 'moderne';
  bienRelu ? ok++ : ko++; console.log(`${bienRelu ? '✅' : '❌'} CV : sections relues`);

  const apercu = await fetch(API + '/cv/apercu', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${tEtu}` }, body: JSON.stringify(contenu) });
  const html = await apercu.text();
  const apercuOk = apercu.status === 200 && html.includes('Kaloum Digital') && html.includes('&lt;script&gt;') && !html.includes('<script>alert');
  apercuOk ? ok++ : ko++; console.log(`${apercuOk ? '✅' : '❌'} [${apercu.status}] CV : aperçu HTML (texte saisi neutralisé)`);

  const fichier = await fetch(API + '/cv/pdf', { headers: { Authorization: `Bearer ${tEtu}` } });
  const octets = Buffer.from(await fichier.arrayBuffer());
  const pdfOk = fichier.status === 200 && octets.subarray(0, 4).toString() === '%PDF' && (fichier.headers.get('content-disposition') ?? '').includes('.pdf');
  pdfOk ? ok++ : ko++; console.log(`${pdfOk ? '✅' : '❌'} [${fichier.status}] CV : PDF téléchargé (${octets.length} octets)`);

  check('CV : utilisé comme CV des candidatures', await call('POST', '/cv/utiliser', { token: tEtu }), 200);
  const cvProfil = await fetch(API + '/profile/cv', { headers: { Authorization: `Bearer ${tEtu}` } });
  const debut = Buffer.from(await cvProfil.arrayBuffer()).subarray(0, 4).toString();
  const cvOk = cvProfil.status === 200 && debut === '%PDF';
  cvOk ? ok++ : ko++; console.log(`${cvOk ? '✅' : '❌'} [${cvProfil.status}] CV : le profil propose le CV généré`);
}

console.log('--- Plan du site (référencement)');
{
  const res = await fetch(API + '/sitemap.xml');
  const xml = await res.text();
  const okSitemap = res.status === 200 && (res.headers.get('content-type') ?? '').includes('xml') && xml.includes('<urlset') && xml.includes('/offres/');
  okSitemap ? ok++ : ko++; console.log(`${okSitemap ? '✅' : '❌'} [${res.status}] Sitemap XML avec les offres ouvertes`);
}

console.log('--- Offres recommandées et alertes email');
const offreReco = check('Offre en informatique au Sénégal', await call('POST', '/offre', { token: tEnt, body: {
  titre: `Stage en génie informatique ${t}`, description: 'Développement web et mobile', duree: '6 mois', pays: 'Sénégal',
  mode_travail: 'sur_site', location: 'Dakar', domaine: 'Informatique', date_debut: today, date_fin: fin, type: 'stage',
  remuneration: 'non_remunere',
} }), 201);
await call('POST', '/offre', { token: tEnt, body: { ...LIEU, titre: `Comptable confirmé ${t}`, description: 'Tenue de la comptabilité',
  duree: 'CDI', location: 'Conakry', domaine: 'Finance', date_debut: today, date_fin: fin, type: 'emploi' } });
const recos = check('Étudiant -> offres recommandées', await call('GET', '/recommandations', { token: tEtu }), 200);
const listeReco = recos.body?.recommandations ?? [];
const recoInfo = listeReco.find((r) => r.offre.id === offreReco.body?.offre?.id);
const recoOk = recoInfo && recoInfo.raisons.includes('Dans votre pays') && !listeReco.some((r) => r.offre.titre.startsWith('Comptable confirmé'));
recoOk ? ok++ : ko++; console.log(`${recoOk ? '✅' : '❌'} Offre pertinente proposée avec ses raisons (${recoInfo?.raisons.join(', ')}), hors sujet écartée`);
check('Entreprise -> recommandations refusées', await call('GET', '/recommandations', { token: tEnt }), 403);
const sortie1 = execFileSync(PHP, ['-d', 'error_reporting=24575', fileURLToPath(new URL('../artisan', import.meta.url)), 'alertes:envoyer'], { encoding: 'utf8' });
const alerteRecue = readFileSync(JOURNAL, 'utf8').split(/\r?\n/).some((l) => l.includes(`To: ${etu.email}`))
  && readFileSync(JOURNAL, 'utf8').includes(`Stage en génie informatique ${t}`);
alerteRecue ? ok++ : ko++; console.log(`${alerteRecue ? '✅' : '❌'} Alerte email envoyée avec l'offre (${sortie1.trim()})`);
const sortie2 = execFileSync(PHP, ['-d', 'error_reporting=24575', fileURLToPath(new URL('../artisan', import.meta.url)), 'alertes:envoyer'], { encoding: 'utf8' });
const pasDeDoublon = /^0 alerte/.test(sortie2.trim());
pasDeDoublon ? ok++ : ko++; console.log(`${pasDeDoublon ? '✅' : '❌'} Pas de second email pour les mêmes offres (${sortie2.trim()})`);
const lien = new URL(adminDeTestArgs(['lien-alerte', etu.email]));
const u = lien.searchParams.get('u'), signature = lien.searchParams.get('signature');
check('Désinscription avec un lien falsifié -> refusée', await call('POST', `/alertes/desinscription/${u}?signature=faux`), 403);
check('Désinscription des alertes (lien de l\'email)', await call('POST', `/alertes/desinscription/${u}?signature=${signature}`), 200);
const apres = await call('GET', '/recommandations', { token: tEtu });
apres.body?.alertes_email === false ? ok++ : ko++; console.log(`${apres.body?.alertes_email === false ? '✅' : '❌'} Alertes désactivées`);
check('Réactiver les alertes depuis le profil', await call('PUT', '/profile', { token: tEtu, body: { alertes_email: true } }), 200);
const infosOk = prof.body.date_naissance === '2003-05-12' && prof.body.pays === 'Sénégal' && prof.body.faculte === 'Faculté des sciences' && prof.body.type_profil === 'etudiant';
infosOk ? ok++ : ko++; console.log(`${infosOk ? '✅' : '❌'} Pays, faculté et type enregistrés`);
if (prof.body.telephone === '+224 620 00 00 00') { ok++; console.log('✅ Téléphone conservé avec le +224'); }
else { ko++; console.log('❌ Téléphone =', prof.body.telephone); }

console.log('--- Paramètres du site (nom, contact, logo)');
const params0 = check('Lecture publique des paramètres', await call('GET', '/parametres'), 200);
const origine = { nom_plateforme: params0.body.nom_plateforme, telephone: params0.body.telephone };
check('Étudiant -> modifier les paramètres refusé', await call('PUT', '/parametres', { token: tEtu, body: { nom_plateforme: 'Pirate' } }), 403);
check('Admin -> email de contact invalide refusé', await call('PUT', '/parametres', { token: tAdm, body: { email_contact: 'pas-un-email' } }), 422);
check('Admin -> lien Facebook en http refusé', await call('PUT', '/parametres', { token: tAdm, body: { facebook: 'http://facebook.com/x' } }), 422);
check('Admin -> modifier nom + téléphone', await call('PUT', '/parametres', { token: tAdm, body: { nom_plateforme: 'StageGN Test', telephone: '+224 600 00 00 00' } }), 200);
const params1 = await call('GET', '/parametres');
if (params1.body.nom_plateforme === 'StageGN Test' && params1.body.telephone === '+224 600 00 00 00') { ok++; console.log('✅ Nouvelles valeurs visibles publiquement (cache vidé)'); }
else { ko++; console.log('❌ Valeurs lues :', params1.body.nom_plateforme, params1.body.telephone); }
// PNG 1x1 valide
const png = Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='), (c) => c.charCodeAt(0));
check('Admin -> envoyer un logo PNG', await callForm('/parametres/logo', tAdm, { logo: { blob: new Blob([png], { type: 'image/png' }), nom: 'logo.png' } }), 200);
check('Admin -> logo SVG refusé (sécurité)', await callForm('/parametres/logo', tAdm, { logo: { blob: new Blob(['<svg xmlns="http://www.w3.org/2000/svg"/>'], { type: 'image/svg+xml' }), nom: 'logo.svg' } }), 422);
const logo = await fetch(API + '/parametres/logo');
check('Lecture publique du logo', { status: logo.status, body: logo.headers.get('content-type') }, 200);
check('Admin -> supprimer le logo', await call('DELETE', '/parametres/logo', { token: tAdm }), 200);
// Photos de l'accueil (haut de page et bloc entreprises)
check('Photo de l\'accueil absente par défaut', { status: (await fetch(API + '/parametres/photos/accueil_1')).status }, 404);
check('Étudiant -> envoyer une photo refusé', await callForm('/parametres/photos/accueil_1', tEtu, { photo: { blob: new Blob([png], { type: 'image/png' }), nom: 'photo.png' } }), 403);
check('Admin -> envoyer une photo de l\'accueil', await callForm('/parametres/photos/accueil_1', tAdm, { photo: { blob: new Blob([png], { type: 'image/png' }), nom: 'photo.png' } }), 200);
check('Admin -> photo SVG refusée (sécurité)', await callForm('/parametres/photos/entreprises', tAdm, { photo: { blob: new Blob(['<svg xmlns="http://www.w3.org/2000/svg"/>'], { type: 'image/svg+xml' }), nom: 'photo.svg' } }), 422);
check('Admin -> emplacement de photo inconnu', await callForm('/parametres/photos/pirate', tAdm, { photo: { blob: new Blob([png], { type: 'image/png' }), nom: 'photo.png' } }), 404);
const photo = await fetch(API + '/parametres/photos/accueil_1');
check('Lecture publique de la photo', { status: photo.status, body: photo.headers.get('content-type') }, 200);
check('Admin -> rétablir la photo d\'origine', await call('DELETE', '/parametres/photos/accueil_1', { token: tAdm }), 200);
// Photos des pages de connexion (candidats, entreprises)
check('Admin -> photo de la connexion pro', await callForm('/parametres/photos/connexion_pro', tAdm, { photo: { blob: new Blob([png], { type: 'image/png' }), nom: 'photo.png' } }), 200);
check('Lecture publique de la photo de connexion', { status: (await fetch(API + '/parametres/photos/connexion_pro')).status }, 200);
check('Admin -> rétablir la photo de connexion', await call('DELETE', '/parametres/photos/connexion_pro', { token: tAdm }), 200);
check('Restauration des paramètres d\'origine', await call('PUT', '/parametres', { token: tAdm, body: origine }), 200);

console.log('--- Priorité 2 : types d\'offre, pages publiques, suivi, CV de profil');
check('Type d\'offre inconnu refusé', await call('POST', '/offre', { token: tEnt, body: { ...LIEU,
  titre: 'X', description: 'X', duree: '1 mois', location: 'Conakry', date_debut: today, date_fin: today, type: 'benevolat',
} }), 422);
const offreAlt = check('Créer une offre d\'alternance', await call('POST', '/offre', { token: tEnt, body: { ...LIEU,
  titre: `Alternance comptable ${t}`, description: 'Alternance de test', duree: '12 mois', location: 'Conakry',
  date_debut: today, date_fin: fin, type: 'alternance', domaine: 'Finance', niveau_requis: 'Bac+2', experience: 'debutant',
} }), 201);
const altId = offreAlt.body.offre?.id;
if (offreAlt.body.offre?.type === 'alternance' && offreAlt.body.offre?.domaine === 'Finance') { ok++; console.log('✅ Type, domaine enregistrés'); }
else { ko++; console.log('❌ Offre :', JSON.stringify(offreAlt.body.offre).slice(0, 200)); }
const pub = check('Page publique de l\'offre (sans compte)', await call('GET', `/public/offres/${altId}`), 200);
// Expérience demandée (débutant, 2 à 5 ans, confirmé, cadre ; vide = non précisé)
if (offreAlt.body.offre?.experience === 'debutant' && pub.body.experience === 'debutant') { ok++; console.log('✅ Expérience demandée enregistrée et publique'); }
else { ko++; console.log('❌ Expérience :', offreAlt.body.offre?.experience, pub.body.experience); }
check('Expérience inconnue refusée', await call('POST', '/offre', { token: tEnt, body: { ...LIEU,
  titre: `Expérience inconnue ${t}`, description: 'X', duree: '1 mois', location: 'Conakry', date_debut: today, date_fin: fin, experience: 'expert',
} }), 422);
const corpsAlt = { ...LIEU, titre: `Alternance comptable ${t}`, description: 'Alternance de test', duree: '12 mois', location: 'Conakry',
  date_debut: today, date_fin: fin, type: 'alternance', domaine: 'Finance', niveau_requis: 'Bac+2' };
const majExp = check('Modifier l\'expérience (2 à 5 ans)', await call('PUT', `/offre/${altId}`, { token: tEnt, body: { ...corpsAlt, experience: 'intermediaire' } }), 200);
const sansExp = check('Expérience « non précisé »', await call('PUT', `/offre/${altId}`, { token: tEnt, body: { ...corpsAlt, experience: null } }), 200);
if (majExp.body.offre?.experience === 'intermediaire' && sansExp.body.offre?.experience === null) { ok++; console.log('✅ Expérience modifiée puis retirée'); }
else { ko++; console.log('❌ Expérience modifiée :', majExp.body.offre?.experience, sansExp.body.offre?.experience); }

console.log('--- Lot 2 : lien de candidature externe, offres d\'organisme (admin)');
const corpsLien = { ...LIEU, titre: `Chargé de projet ${t}`, description: 'Offre avec lien externe', duree: '12 mois', location: 'Conakry',
  date_debut: today, date_fin: fin, type: 'emploi' };
for (const [libelle, lien] of [['http://', 'http://exemple.org/postuler'], ['javascript:', 'javascript:alert(1)'], ['sans https', 'exemple.org/postuler']]) {
  check(`Lien de candidature ${libelle} refusé`, await call('POST', '/offre', { token: tEnt, body: { ...corpsLien, lien_candidature: lien } }), 422);
}
const offreLien = check('Entreprise vérifiée : offre avec lien externe', await call('POST', '/offre', { token: tEnt, body: { ...corpsLien, lien_candidature: 'https://exemple.org/postuler' } }), 201);
const lienId = offreLien.body.offre?.id;
const pubLien = check('Page publique : lien de candidature', await call('GET', `/public/offres/${lienId}`), 200);
if (pubLien.body.lien_candidature === 'https://exemple.org/postuler') { ok++; console.log('✅ Lien externe public'); }
else { ko++; console.log('❌ Lien :', pubLien.body.lien_candidature); }
check('Postuler sur Nimba Jobs à une offre à lien externe -> refusé', await call('POST', '/postuler', { token: tEtu, body: {
  offre_id: lienId, lettre_motivation: lettre,
} }), 422);
const sansLien = check('Retirer le lien (retour à la candidature sur Nimba Jobs)', await call('PUT', `/offre/${lienId}`, { token: tEnt, body: corpsLien }), 200);
if (sansLien.body.offre?.lien_candidature === null) { ok++; console.log('✅ Lien retiré'); }
else { ko++; console.log('❌ Lien non retiré :', sansLien.body.offre?.lien_candidature); }
check('Entreprise : champ organisme ignoré', await call('PUT', `/offre/${lienId}`, { token: tEnt, body: { ...corpsLien, organisme: 'Autre nom' } }), 200);
const relueLien = await call('GET', `/public/offres/${lienId}`);
if (relueLien.body.organisme === null && relueLien.body.entreprise_id) { ok++; console.log('✅ Une entreprise ne peut pas se renommer en organisme'); }
else { ko++; console.log('❌ Organisme :', relueLien.body.organisme); }
check('Supprimer l\'offre à lien', await call('DELETE', `/offre/${lienId}`, { token: tEnt }), 200);

const corpsOrg = { ...LIEU, titre: `Assistant de programme ${t}`, description: 'Offre publiée par l\'admin', duree: '6 mois', location: 'Conakry',
  date_debut: today, date_fin: fin, type: 'emploi' };
check('Étudiant -> publier une offre refusé', await call('POST', '/offre', { token: tEtu, body: { ...corpsOrg, organisme: 'X', lien_candidature: 'https://exemple.org' } }), 403);
check('Admin : offre sans entreprise ni organisme -> refusé', await call('POST', '/offre', { token: tAdm, body: { ...corpsOrg, lien_candidature: 'https://exemple.org/postuler' } }), 422);
check('Admin : offre d\'organisme sans lien -> refusé', await call('POST', '/offre', { token: tAdm, body: { ...corpsOrg, organisme: 'Fondation Exemple' } }), 422);
const offreOrg = check('Admin : publier pour un organisme', await call('POST', '/offre', { token: tAdm, body: { ...corpsOrg, organisme: 'Fondation Exemple', lien_candidature: 'https://exemple.org/postuler' } }), 201);
const orgId = offreOrg.body.offre?.id;
if (offreOrg.body.offre?.entreprise_id === null && offreOrg.body.entreprise_nom === 'Fondation Exemple') { ok++; console.log('✅ Offre d\'organisme sans compte entreprise'); }
else { ko++; console.log('❌ Organisme :', JSON.stringify(offreOrg.body).slice(0, 200)); }
const listeOrg = check('Liste publique des offres', await call('GET', '/offre'), 200);
const dansListe = (listeOrg.body ?? []).find((o) => o.id === orgId);
if (dansListe?.entreprise_nom === 'Fondation Exemple') { ok++; console.log('✅ Offre d\'organisme visible sur l\'accueil'); }
else { ko++; console.log('❌ Offre d\'organisme absente de la liste'); }
const pubOrg = check('Page publique de l\'offre d\'organisme', await call('GET', `/public/offres/${orgId}`), 200);
if (pubOrg.body.entreprise === null && pubOrg.body.entreprise_nom === 'Fondation Exemple') { ok++; console.log('✅ Page publique sans entreprise'); }
else { ko++; console.log('❌ Page publique :', JSON.stringify(pubOrg.body).slice(0, 200)); }
check('Postuler sur Nimba Jobs à une offre d\'organisme -> refusé', await call('POST', '/postuler', { token: tEtu, body: { offre_id: orgId, lettre_motivation: lettre } }), 422);
check('Entreprise -> modifier l\'offre de l\'admin refusé', await call('PUT', `/offre/${orgId}`, { token: tEnt, body: { ...corpsOrg, organisme: 'X', lien_candidature: 'https://exemple.org' } }), 403);
check('Admin : retirer le lien d\'une offre d\'organisme -> refusé', await call('PUT', `/offre/${orgId}`, { token: tAdm, body: { ...corpsOrg, organisme: 'Fondation Exemple' } }), 422);
const majOrg = check('Admin : modifier l\'offre d\'organisme', await call('PUT', `/offre/${orgId}`, { token: tAdm, body: { ...corpsOrg, organisme: 'Fondation Exemple Afrique', lien_candidature: 'https://exemple.org/candidater' } }), 200);
if (majOrg.body.offre?.organisme === 'Fondation Exemple Afrique' && majOrg.body.offre?.lien_candidature === 'https://exemple.org/candidater') { ok++; console.log('✅ Organisme et lien modifiés'); }
else { ko++; console.log('❌ Modification :', JSON.stringify(majOrg.body.offre).slice(0, 200)); }
check('Admin : relire l\'offre (formulaire de modification)', await call('GET', `/offre/${orgId}`, { token: tAdm }), 200);
check('Admin : supprimer l\'offre d\'organisme', await call('DELETE', `/offre/${orgId}`, { token: tAdm }), 200);


console.log('--- Lot 3 : offres de bourses');
const corpsBourse = { titre: `Bourse de master ${t}`, description: 'Bourse d\'études complète', duree: '2 ans', pays: 'Maroc',
  date_debut: today, date_fin: fin, type: 'bourse', niveau_requis: 'Licence (Bac+3)' };
check('Bourse : ce que couvre la bourse inconnu -> refusé', await call('POST', '/offre', { token: tEnt, body: { ...corpsBourse, couverture: ['repas'] } }), 422);
check('Bourse : pays d\'études obligatoire', await call('POST', '/offre', { token: tEnt, body: { ...corpsBourse, pays: undefined } }), 422);
const bourse = check('Entreprise : publier une bourse (sans ville ni mode de travail)', await call('POST', '/offre', { token: tEnt, body: {
  ...corpsBourse, couverture: ['scolarite', 'allocation', 'scolarite'], salaire: 100000, devise: 'XOF', mode_travail: 'teletravail',
} }), 201);
const bo = bourse.body.offre ?? {};
if (bo.type === 'bourse' && JSON.stringify(bo.couverture) === '["scolarite","allocation"]' && bo.salaire === null && bo.devise === null && bo.mode_travail === 'sur_site') {
  ok++; console.log('✅ Bourse : couverture gardée, ni rémunération ni mode de travail');
} else { ko++; console.log('❌ Bourse :', JSON.stringify(bourse.body ?? {}).slice(0, 300)); }
const pubBourse = check('Bourse : page publique', await call('GET', `/public/offres/${bo.id}`), 200);
if (pubBourse.body.type === 'bourse' && pubBourse.body.couverture?.length === 2) { ok++; console.log('✅ Bourse : couverture publique'); }
else { ko++; console.log('❌ Bourse publique :', JSON.stringify(pubBourse.body ?? {}).slice(0, 200)); }
const majBourse = check('Bourse : modifier sans renvoyer le type', await call('PUT', `/offre/${bo.id}`, { token: tEnt, body: { ...corpsBourse, type: undefined, couverture: ['logement'] } }), 200);
if (majBourse.body.offre?.type === 'bourse' && JSON.stringify(majBourse.body.offre?.couverture) === '["logement"]') { ok++; console.log('✅ Bourse modifiée'); }
else { ko++; console.log('❌ Bourse modifiée :', JSON.stringify(majBourse.body ?? {}).slice(0, 200)); }
check('Bourse devenue emploi : mode de travail exigé', await call('PUT', `/offre/${bo.id}`, { token: tEnt, body: { ...corpsBourse, type: 'emploi' } }), 422);
const enEmploi = check('Bourse devenue emploi', await call('PUT', `/offre/${bo.id}`, { token: tEnt, body: { ...corpsBourse, ...LIEU, location: 'Rabat', type: 'emploi', couverture: ['logement'] } }), 200);
if (enEmploi.body.offre?.couverture === null) { ok++; console.log('✅ Couverture retirée hors bourse'); }
else { ko++; console.log('❌ Couverture :', enEmploi.body.offre?.couverture); }
check('Supprimer la bourse de test', await call('DELETE', `/offre/${bo.id}`, { token: tEnt }), 200);
const bourseOrg = check('Admin : bourse d\'un organisme avec lien', await call('POST', '/offre', { token: tAdm, body: {
  ...corpsBourse, titre: `Bourse d'excellence ${t}`, organisme: 'Fondation Exemple', lien_candidature: 'https://exemple.org/bourses', couverture: ['scolarite', 'voyage', 'assurance'],
} }), 201);
check('Admin : supprimer la bourse d\'organisme', await call('DELETE', `/offre/${bourseOrg.body.offre?.id}`, { token: tAdm }), 200);

console.log('--- Pays du monde pour les bourses');
const bourseCanada = check('Bourse : étudier au Canada', await call('POST', '/offre', { token: tEnt, body: { ...corpsBourse, pays: 'Canada', location: 'Montréal' } }), 201);
check('Bourse : pays inventé refusé', await call('POST', '/offre', { token: tEnt, body: { ...corpsBourse, pays: 'Pays imaginaire' } }), 422);
check('Emploi : hors d\'Afrique refusé', await call('POST', '/offre', { token: tEnt, body: { ...corpsBourse, ...LIEU, pays: 'Canada', location: 'Toronto', type: 'emploi' } }), 422);
check('Bourse au Canada devenue emploi : refusée', await call('PUT', `/offre/${bourseCanada.body.offre?.id}`, { token: tEnt, body: { ...corpsBourse, ...LIEU, pays: 'Canada', location: 'Toronto', type: 'emploi' } }), 422);
check('Supprimer la bourse au Canada', await call('DELETE', `/offre/${bourseCanada.body.offre?.id}`, { token: tEnt }), 200);

check('Page publique d\'une offre inexistante -> 404', await call('GET', '/public/offres/99999999'), 404);
check('Page publique de l\'entreprise', await call('GET', `/public/entreprises/${pub.body.entreprise_id ?? pub.body.entreprise?.id}`), 200);

check('Profil : CV .txt refusé', await callForm('/profile/cv', tEtu, { cv: { blob: new Blob(['x'], { type: 'text/plain' }), nom: 'cv.txt' } }), 422);
const cvp = check('Profil : enregistrer son CV une fois', await callForm('/profile/cv', tEtu, { cv: pdf() }), 200);
if (cvp.body.profile?.a_un_cv === true && !('cv' in cvp.body.profile)) { ok++; console.log('✅ a_un_cv = true, chemin du fichier non exposé'); }
else { ko++; console.log('❌ Profil :', JSON.stringify(cvp.body.profile).slice(0, 200)); }
const cand2 = check('Postuler SANS fichier : CV du profil réutilisé', await call('POST', '/postuler', { token: tEtu, body: {
  offre_id: altId, lettre_motivation: lettre,
} }), 201);
const c2 = cand2.body.candidature?.id;
const dl2 = await fetch(`${API}/candidature/${c2}/cv`, { headers: { Authorization: `Bearer ${tEnt}` } });
check('Entreprise -> CV copié téléchargeable', { status: dl2.status, body: dl2.headers.get('content-type') }, 200);
const vue = await call('GET', '/mes-candidatures', { token: tEtu });
const vueC2 = JSON.stringify(vue.body).includes('"status":"vue"');
vueC2 ? ok++ : ko++; console.log(`${vueC2 ? '✅' : '❌'} Ouvrir le CV marque la candidature "vue"`);
check('Entretien sans date ni lieu refusé', await call('PUT', `/candidature/${c2}/statut`, { token: tEnt, body: { status: 'entretien' } }), 422);
check('Entretien dans le passé refusé', await call('PUT', `/candidature/${c2}/statut`, { token: tEnt, body: {
  status: 'entretien', date_entretien: '2025-01-01 10:00', lieu_entretien: 'Kaloum',
} }), 422);
check('Retour à "reçue" impossible', await call('PUT', `/candidature/${c2}/statut`, { token: tEnt, body: { status: 'en_attente' } }), 422);
check('Étudiant -> changer le statut refusé', await call('PUT', `/candidature/${c2}/statut`, { token: tEtu, body: { status: 'acceptee' } }), 403);
check('Programmer un entretien (date future + lieu + message)', await call('PUT', `/candidature/${c2}/statut`, { token: tEnt, body: {
  status: 'entretien', date_entretien: `${fin} 10:00`, lieu_entretien: 'Siège, Kaloum', message: 'Venez avec une pièce d\'identité.',
} }), 200);
check('Étudiant -> retirer une candidature en entretien refusé', await call('DELETE', `/candidature/${c2}`, { token: tEtu }), 422);
check('Refuser avec un motif', await call('PUT', `/candidature/${c2}/statut`, { token: tEnt, body: {
  status: 'refusee', message: 'Profil intéressant, mais poste pourvu.',
} }), 200);
const suivi = await call('GET', '/mes-candidatures', { token: tEtu });
const vuMsg = JSON.stringify(suivi.body).includes('poste pourvu');
vuMsg ? ok++ : ko++; console.log(`${vuMsg ? '✅' : '❌'} Le candidat voit le message de l'entreprise`);

check('Passer professionnel sans poste ni expérience -> refusé', await call('PUT', '/profile', { token: tEtu, body: {
  type_profil: 'professionnel', domaine: 'Finance et comptabilité',
} }), 422);
check('Profil professionnel : domaine, poste, expérience, compétences', await call('PUT', '/profile', { token: tEtu, body: {
  type_profil: 'professionnel', domaine: 'Finance et comptabilité', poste: 'Comptable', experience: '6-10',
  ville: 'Dakar', competences: [' Excel ', 'Comptabilité', 'Excel', ''], disponibilite: 'Immédiate',
} }), 200);
const prof2 = await call('GET', '/profile', { token: tEtu });
const nettoye = prof2.body.faculte === null && prof2.body.niveau_etude === null && prof2.body.poste === 'Comptable';
nettoye ? ok++ : ko++; console.log(`${nettoye ? '✅' : '❌'} Infos étudiantes retirées en passant professionnel`);
const compOk = JSON.stringify(prof2.body.competences) === '["Excel","Comptabilité"]';
compOk ? ok++ : ko++; console.log(`${compOk ? '✅' : '❌'} Compétences nettoyées : ${JSON.stringify(prof2.body.competences)}`);
check('Profil : retirer son CV', await call('DELETE', '/profile/cv', { token: tEtu }), 200);
const offre3 = await call('POST', '/offre', { token: tEnt, body: { ...LIEU,
  titre: `Emploi ${t}`, description: 'Test', duree: 'CDI', location: 'Conakry', date_debut: today, date_fin: fin, type: 'emploi',
} });
check('Postuler sans fichier ni CV de profil -> refusé', await call('POST', '/postuler', { token: tEtu, body: {
  offre_id: offre3.body.offre?.id, lettre_motivation: lettre,
} }), 422);

console.log('--- Double authentification (code par email)');
check('Mauvais mot de passe -> refusé, aucun code', await call('POST', '/login', { body: { email: etu.email, password: 'faux-mdp-123' } }), 401);
const d1 = check('Mot de passe correct -> 202 + challenge', await call('POST', '/login', { body: etu }), 202);
if (d1.body?.challenge?.length === 64 && /\*/.test(d1.body?.email_masque ?? '') && !d1.body?.access_token) { ok++; console.log(`✅ Challenge opaque, email masqué (${d1.body.email_masque}), pas de jeton`); }
else { ko++; console.log('❌ Réponse inattendue :', JSON.stringify(d1.body)); }
const bon = dernierCode(etu.email);
const faux = bon === '000000' ? '111111' : '000000';
const e1 = check('Code faux -> 422 avec essais restants', await call('POST', '/login/otp/verifier', { body: { challenge: d1.body.challenge, code: faux } }), 422);
if (e1.body?.essais_restants === 4) { ok++; console.log('✅ 4 essais restants'); } else { ko++; console.log('❌ essais_restants =', e1.body?.essais_restants); }
check('Code mal formé (4 chiffres) -> 422', await call('POST', '/login/otp/verifier', { body: { challenge: d1.body.challenge, code: '1234' } }), 422);
check('Challenge inconnu -> 410', await call('POST', '/login/otp/verifier', { body: { challenge: 'x'.repeat(64), code: bon } }), 410);
check('Renvoi immédiat -> 429 (attendre 60 s)', await call('POST', '/login/otp/renvoyer', { body: { challenge: d1.body.challenge } }), 429);
check('Bon code -> jeton', await call('POST', '/login/otp/verifier', { body: { challenge: d1.body.challenge, code: bon } }), 200);
check('Code déjà utilisé -> 410', await call('POST', '/login/otp/verifier', { body: { challenge: d1.body.challenge, code: bon } }), 410);
const d2 = await call('POST', '/login', { body: etu });
for (let i = 0; i < 4; i++) await call('POST', '/login/otp/verifier', { body: { challenge: d2.body.challenge, code: faux } });
check('5e code faux -> 410, il faut se reconnecter', await call('POST', '/login/otp/verifier', { body: { challenge: d2.body.challenge, code: faux } }), 410);
check('Bon code après blocage -> 410', await call('POST', '/login/otp/verifier', { body: { challenge: d2.body.challenge, code: dernierCode(etu.email) } }), 410);

console.log('--- Mot de passe oublié');
remettreLimites(); // les parties précédentes ont beaucoup connecté l'entreprise de test
check('Email invalide -> 422', await call('POST', '/mot-de-passe/oublie', { body: { email: 'pas-un-email' } }), 422);
const inconnu = check('Email inconnu -> même réponse 202 (anti-énumération)', await call('POST', '/mot-de-passe/oublie', { body: { email: `inconnu.${t}@test.gn` } }), 202);
check('Code pour un email inconnu -> 422 (rien ne fuit)', await call('POST', '/mot-de-passe/verifier', { body: { challenge: inconnu.body.challenge, code: '123456' } }), 422);
const m1 = check('Email existant -> code envoyé', await call('POST', '/mot-de-passe/oublie', { body: { email: ent.email } }), 202);
const codeReinit = dernierCodeReinit(ent.email);
if (codeReinit?.length === 6 && m1.body.challenge?.length === 64) { ok++; console.log('✅ Code à 6 chiffres envoyé, challenge opaque'); } else { ko++; console.log('❌ code =', codeReinit); }
const fauxReinit = codeReinit === '000000' ? '111111' : '000000';
const mf = check('Code faux -> 422', await call('POST', '/mot-de-passe/verifier', { body: { challenge: m1.body.challenge, code: fauxReinit } }), 422);
if (mf.body?.essais_restants === 4) { ok++; console.log('✅ 4 essais restants'); } else { ko++; console.log('❌ essais_restants =', mf.body?.essais_restants); }
const mv = check('Bon code -> jeton de réinitialisation', await call('POST', '/mot-de-passe/verifier', { body: { challenge: m1.body.challenge, code: codeReinit } }), 200);
check('Code réutilisé -> 410', await call('POST', '/mot-de-passe/verifier', { body: { challenge: m1.body.challenge, code: codeReinit } }), 410);
const nouveau = 'NouveauMdp-2026';
check('Confirmation différente -> 422', await call('POST', '/mot-de-passe/reinitialiser', { body: { jeton: mv.body.jeton, password: nouveau, password_confirmation: nouveau + 'x' } }), 422);
check('Même mot de passe que l\'ancien -> 422', await call('POST', '/mot-de-passe/reinitialiser', { body: { jeton: mv.body.jeton, password: ent.password, password_confirmation: ent.password } }), 422);
const reinit = check('Nouveau mot de passe enregistré', await call('POST', '/mot-de-passe/reinitialiser', { body: { jeton: mv.body.jeton, password: nouveau, password_confirmation: nouveau } }), 200);
if (reinit.body?.espace === 'pro') { ok++; console.log('✅ Retour vers le portail pro indiqué'); } else { ko++; console.log('❌ espace =', reinit.body?.espace); }
check('Jeton réutilisé -> 410', await call('POST', '/mot-de-passe/reinitialiser', { body: { jeton: mv.body.jeton, password: 'Autre-mdp-2026', password_confirmation: 'Autre-mdp-2026' } }), 410);
check('Ancien mot de passe refusé', await call('POST', '/login', { body: { ...ent, espace: 'pro' } }), 401);
check('Nouveau mot de passe accepté (code envoyé)', await call('POST', '/login', { body: { email: ent.email, password: nouveau, espace: 'pro' } }), 202);

console.log('--- Emploi (confirmation d\'embauche) et freelance (fiche de mission)');
{
  const pdfOk = async (label, chemin, token) => {
    const r = await fetch(API + chemin, { headers: { Authorization: `Bearer ${token}` } });
    const octets = Buffer.from(await r.arrayBuffer());
    const bon = r.status === 200 && octets.subarray(0, 4).toString() === '%PDF';
    bon ? ok++ : ko++; console.log(`${bon ? '✅' : '❌'} [${r.status}] ${label} (${octets.length} octets)`);
  };
  /** Offre + candidature + acceptation ; renvoie le dossier ouvert */
  const ouvrir = async (type, titre, extra = {}) => {
    const o = await call('POST', '/offre', { token: tEnt, body: { ...LIEU, titre: `${titre} ${t}`, description: `Description ${titre}`,
      duree: type === 'emploi' ? 'CDI' : '1 mois', location: 'Conakry', date_debut: today, date_fin: fin, type, ...extra } });
    const c = await callForm('/postuler', tEtu, { offre_id: String(o.body.offre?.id), lettre_motivation: lettre, cv: pdf() });
    adminDeTestArgs(['entretien-passe', String(c.body.candidature?.id)]); // pas d'acceptation sans entretien
    const acc = await call('PUT', `/candidature/${c.body.candidature?.id}/statut`, { token: tEnt, body: { status: 'acceptee' } });
    return acc.body?.stage_id ? (await call('GET', `/stages/${acc.body.stage_id}`, { token: tEnt })).body : null;
  };

  // ---------- Emploi
  const emploi = await ouvrir('emploi', 'Comptable');
  const okEmploi = emploi?.nature === 'emploi' && emploi?.type_contrat === 'CDI' && emploi?.convention?.date_fin === null
    && emploi?.libelles?.document === "confirmation d'embauche" && Object.keys(emploi?.criteres ?? {}).length === 0;
  okEmploi ? ok++ : ko++; console.log(`${okEmploi ? '✅' : '❌'} Emploi accepté -> dossier d'embauche (CDI repris de l'offre, sans date de fin)`);
  const eid = emploi?.id;
  const embauche = { type_contrat: 'CDD', date_debut: today, lieu: 'Siège, Kaloum', missions: 'Tenue de la comptabilité.',
    tuteur_nom: 'Ibrahima Sow', tuteur_email: 'daf@exemple.com', gratification: 3000000, devise: 'GNF' };
  check('Embauche : CDD sans date de fin refusé', await call('PUT', `/stages/${eid}/convention`, { token: tEnt, body: embauche }), 422);
  check('Embauche : type de contrat inconnu refusé', await call('PUT', `/stages/${eid}/convention`, { token: tEnt, body: { ...embauche, type_contrat: 'Stage' } }), 422);
  check('Embauche : CDD complété', await call('PUT', `/stages/${eid}/convention`, { token: tEnt, body: { ...embauche, date_fin: fin } }), 200);
  check('Embauche : CDI (sans date de fin)', await call('PUT', `/stages/${eid}/convention`, { token: tEnt, body: { ...embauche, type_contrat: 'CDI' } }), 200);
  check('Embauche : validation employeur', await call('POST', `/stages/${eid}/convention/valider`, { token: tEnt, body: { signataire: 'Ibrahima Sow, DAF' } }), 200);
  check('Embauche : validation salarié', await call('POST', `/stages/${eid}/convention/valider`, { token: tEtu }), 200);
  await pdfOk('Confirmation d\'embauche PDF', `/stages/${eid}/convention/pdf`, tEtu);
  check('Emploi : pas de points d\'étape', await call('POST', `/stages/${eid}/suivis`, { token: tEtu, body: { titre: 'S1', contenu: 'x' } }), 422);
  const finContrat = check('Emploi : fin de contrat (sans grille)', await call('POST', `/stages/${eid}/evaluation`, { token: tEnt, body: { date_fin_effective: today } }), 200);
  const certificat = finContrat.body?.stage?.statut === 'evalue' && finContrat.body?.stage?.evaluation === null && !!finContrat.body?.stage?.attestation_code;
  certificat ? ok++ : ko++; console.log(`${certificat ? '✅' : '❌'} Certificat de travail délivré avec un code`);
  await pdfOk('Certificat de travail PDF', `/stages/${eid}/attestation/pdf`, tEtu);
  const vEmploi = await call('GET', `/public/attestations/${finContrat.body?.stage?.attestation_code}`);
  const vOk = vEmploi.body?.document === 'certificat de travail' && vEmploi.body?.type_contrat === 'CDI';
  vOk ? ok++ : ko++; console.log(`${vOk ? '✅' : '❌'} Vérification publique : certificat de travail (CDI)`);

  // ---------- Freelance
  const mission = await ouvrir('freelance', 'Site vitrine', { remuneration: 'montant', salaire: 1500000, devise: 'GNF', salaire_periode: 'mission' });
  const okMission = mission?.nature === 'mission' && mission?.libelles?.document === 'fiche de mission' && 'respect_delais' in (mission?.criteres ?? {});
  okMission ? ok++ : ko++; console.log(`${okMission ? '✅' : '❌'} Freelance accepté -> fiche de mission (grille propre aux missions)`);
  const mid = mission?.id;
  const fiche = { date_debut: today, date_fin: fin, missions: 'Maquette, intégration, mise en ligne.', tuteur_nom: 'Aminata Barry', tuteur_email: 'client@exemple.com',
    gratification: 1500000, devise: 'GNF' };
  check('Mission : type de contrat interdit', await call('PUT', `/stages/${mid}/convention`, { token: tEnt, body: { ...fiche, type_contrat: 'CDI' } }), 422);
  check('Mission : fiche complétée (lieu facultatif)', await call('PUT', `/stages/${mid}/convention`, { token: tEnt, body: fiche }), 200);
  check('Mission : validation client', await call('POST', `/stages/${mid}/convention/valider`, { token: tEnt, body: { signataire: 'Aminata Barry' } }), 200);
  check('Mission : validation prestataire', await call('POST', `/stages/${mid}/convention/valider`, { token: tEtu }), 200);
  await pdfOk('Fiche de mission PDF', `/stages/${mid}/convention/pdf`, tEnt);
  check('Mission : critère de stage refusé (grille de mission attendue)', await call('POST', `/stages/${mid}/evaluation`, { token: tEnt, body: {
    date_fin_effective: today, notes: { qualite_travail: 4 }, appreciation: 'x', recommande: true } }), 422);
  const notesMission = { qualite_livrables: 4, respect_delais: 3, communication: 4, professionnalisme: 4 };
  const clos = check('Mission : clôture avec évaluation', await call('POST', `/stages/${mid}/evaluation`, { token: tEnt, body: {
    date_fin_effective: today, notes: notesMission, appreciation: 'Livré à temps, très propre.', recommande: true } }), 200);
  await pdfOk('Attestation de mission PDF', `/stages/${mid}/attestation/pdf`, tEtu);
  const vMission = await call('GET', `/public/attestations/${clos.body?.stage?.attestation_code}`);
  const vmOk = vMission.body?.document === 'attestation de mission';
  vmOk ? ok++ : ko++; console.log(`${vmOk ? '✅' : '❌'} Vérification publique : attestation de mission`);

  const liste = await call('GET', '/stages', { token: tEtu });
  const natures = new Set((liste.body ?? []).map((s) => s.nature));
  const tous = ['stage', 'emploi', 'mission'].every((n) => natures.has(n));
  tous ? ok++ : ko++; console.log(`${tous ? '✅' : '❌'} Le candidat voit ses dossiers des trois natures`);

  // ---------- Lot A2 : revenir sur une acceptation
  console.log('--- Annuler une acceptation (motif obligatoire, dossier clos, email au candidat)');
  {
    const o = await call('POST', '/offre', { token: tEnt, body: { ...LIEU, titre: `Stage annulé ${t}`, description: 'Description stage annulé',
      duree: '1 mois', location: 'Conakry', date_debut: today, date_fin: fin, type: 'stage' } });
    const c = await callForm('/postuler', tEtu, { offre_id: String(o.body.offre?.id), lettre_motivation: lettre, cv: pdf() });
    const cid = c.body.candidature?.id;
    adminDeTestArgs(['entretien-passe', String(cid)]);
    const acc = check('Accepter après l\'entretien', await call('PUT', `/candidature/${cid}/statut`, { token: tEnt, body: { status: 'acceptee' } }), 200);
    const route = `/candidature/${cid}/annuler-acceptation`;
    check('Annuler l\'acceptation sans motif -> refusé', await call('POST', route, { token: tEnt, body: {} }), 422);
    check('Candidature acceptée : « Refuser » renvoie vers l\'annulation', await call('PUT', `/candidature/${cid}/statut`, { token: tEnt, body: { status: 'refusee' } }), 422);
    check('Candidat -> annuler l\'acceptation refusé', await call('POST', route, { token: tEtu, body: { motif: 'Je ne suis plus disponible.' } }), 403);
    const ann = check('Entreprise -> annuler l\'acceptation (motif)', await call('POST', route, { token: tEnt, body: { motif: 'Le poste a été supprimé après une réorganisation.' } }), 200);
    const dossierAnnule = (await call('GET', `/stages/${acc.body?.stage_id}`, { token: tEtu })).body;
    const clos = ann.body?.candidature?.status === 'annulee' && dossierAnnule?.statut === 'annule';
    clos ? ok++ : ko++; console.log(`${clos ? '✅' : '❌'} Candidature « acceptation annulée » et dossier de stage clos`);
    const vues = await call('GET', '/mes-candidatures', { token: tEtu });
    const motifCandidat = JSON.stringify(vues.body).includes('réorganisation');
    motifCandidat ? ok++ : ko++; console.log(`${motifCandidat ? '✅' : '❌'} Le candidat voit le motif de l'annulation`);
    check('Acceptation annulée : décision définitive', await call('PUT', `/candidature/${cid}/statut`, { token: tEnt, body: { status: 'acceptee' } }), 422);
  }

  // ---------- Point 15 : avis sur l'entreprise (dossier d'emploi terminé)
  console.log('--- Avis des candidats sur les entreprises (modération, réponse, page publique)');
  const avisBon = { note: 4, criteres: { encadrement: 5, apprentissage: 4, ambiance: 4, engagements: 3 },
    commentaire: 'Équipe accueillante, missions claires et un vrai suivi par le responsable.' };
  const encours = await ouvrir('stage', 'Avis anticipé');
  check('Avis : dossier non terminé -> refusé', await call('POST', `/stages/${encours?.id}/avis`, { token: tEtu, body: avisBon }), 422);
  check('Avis : l\'entreprise ne peut pas se noter', await call('POST', `/stages/${eid}/avis`, { token: tEnt, body: avisBon }), 404);
  check('Avis : note hors échelle refusée', await call('POST', `/stages/${eid}/avis`, { token: tEtu, body: { ...avisBon, note: 6 } }), 422);
  check('Avis : critère manquant refusé', await call('POST', `/stages/${eid}/avis`, { token: tEtu, body: { ...avisBon, criteres: { encadrement: 4 } } }), 422);
  check('Avis : commentaire trop court refusé', await call('POST', `/stages/${eid}/avis`, { token: tEtu, body: { ...avisBon, commentaire: 'Bien.' } }), 422);
  const depot = check('Avis : déposé par le candidat', await call('POST', `/stages/${eid}/avis`, { token: tEtu, body: avisBon }), 201);
  const avisId = depot.body?.avis?.id;
  const attente = depot.body?.avis?.statut === 'en_attente';
  attente ? ok++ : ko++; console.log(`${attente ? '✅' : '❌'} Avis en attente de modération`);

  const entId = emploi?.entreprise?.id;
  const pub0 = await call('GET', `/public/entreprises/${entId}`);
  const invisible = pub0.body?.avis?.nombre === 0 && (pub0.body?.avis?.liste ?? []).length === 0;
  invisible ? ok++ : ko++; console.log(`${invisible ? '✅' : '❌'} Avis non modéré invisible sur la page publique`);
  check('Avis : réponse de l\'entreprise avant publication refusée', await call('PUT', `/avis/${avisId}/reponse`, { token: tEnt, body: { reponse: 'Merci beaucoup !' } }), 404);
  const vueEntAvant = await call('GET', `/stages/${eid}`, { token: tEnt });
  const cacheEnt = vueEntAvant.body?.avis === null;
  cacheEnt ? ok++ : ko++; console.log(`${cacheEnt ? '✅' : '❌'} L'entreprise ne voit pas l'avis avant publication`);

  check('Avis : modération réservée à l\'admin', await call('GET', '/admin/avis', { token: tEtu }), 403);
  const aModerer = check('Admin -> avis à modérer', await call('GET', '/admin/avis', { token: tAdm }), 200);
  const present = (aModerer.body?.avis ?? []).some((a) => a.id === avisId && a.ecrit_par);
  present ? ok++ : ko++; console.log(`${present ? '✅' : '❌'} L'admin voit l'avis et son auteur`);
  check('Admin -> refuser sans motif refusé', await call('PUT', `/admin/avis/${avisId}`, { token: tAdm, body: { decision: 'refuser' } }), 422);
  check('Admin -> refuser avec motif', await call('PUT', `/admin/avis/${avisId}`, { token: tAdm, body: { decision: 'refuser', motif: 'Merci de retirer le nom du responsable.' } }), 200);
  const vueRefus = await call('GET', `/stages/${eid}`, { token: tEtu });
  const corriger = vueRefus.body?.avis?.statut === 'refuse' && !!vueRefus.body?.avis?.motif_refus && vueRefus.body?.a_faire === 'Corriger mon avis' && vueRefus.body?.peut_donner_avis === true;
  corriger ? ok++ : ko++; console.log(`${corriger ? '✅' : '❌'} Avis refusé : motif visible, correction proposée au candidat`);
  check('Avis : corrigé par le candidat', await call('POST', `/stages/${eid}/avis`, { token: tEtu, body: { ...avisBon, commentaire: 'Équipe accueillante, missions claires et un bon suivi au quotidien.' } }), 201);
  check('Admin -> publier l\'avis', await call('PUT', `/admin/avis/${avisId}`, { token: tAdm, body: { decision: 'publier' } }), 200);

  const pub1 = await call('GET', `/public/entreprises/${entId}`);
  const a0 = pub1.body?.avis?.liste?.[0];
  const affiche = pub1.body?.avis?.nombre === 1 && pub1.body?.avis?.moyenne === 4 && pub1.body?.avis?.moyennes?.encadrement === 5
    && /^Salarié · \d{4}$/.test(a0?.auteur ?? '');
  affiche ? ok++ : ko++; console.log(`${affiche ? '✅' : '❌'} Page publique : moyenne, critères et auteur anonyme (${a0?.auteur})`);
  const anonyme = !JSON.stringify(pub1.body?.avis ?? {}).includes(etu.nom) && !JSON.stringify(pub1.body?.avis ?? {}).includes(etu.email);
  anonyme ? ok++ : ko++; console.log(`${anonyme ? '✅' : '❌'} Ni le nom ni l'email du candidat sur la page publique`);
  check('Avis publié : plus modifiable', await call('POST', `/stages/${eid}/avis`, { token: tEtu, body: avisBon }), 422);

  const vueEnt = await call('GET', `/stages/${eid}`, { token: tEnt });
  const repondre = vueEnt.body?.avis?.id === avisId && vueEnt.body?.a_faire === 'Répondre à l’avis';
  repondre ? ok++ : ko++; console.log(`${repondre ? '✅' : '❌'} L'entreprise voit l'avis publié et doit y répondre`);
  check('Avis : le candidat ne répond pas à la place de l\'entreprise', await call('PUT', `/avis/${avisId}/reponse`, { token: tEtu, body: { reponse: 'Merci !' } }), 404);
  check('Avis : réponse de l\'entreprise', await call('PUT', `/avis/${avisId}/reponse`, { token: tEnt, body: { reponse: 'Merci pour ce retour, au plaisir de vous revoir.' } }), 200);
  check('Avis : une seule réponse', await call('PUT', `/avis/${avisId}/reponse`, { token: tEnt, body: { reponse: 'Seconde réponse' } }), 422);
  const pub2 = await call('GET', `/public/entreprises/${entId}`);
  const repOk = !!pub2.body?.avis?.liste?.[0]?.reponse;
  repOk ? ok++ : ko++; console.log(`${repOk ? '✅' : '❌'} Réponse de l'entreprise affichée sous l'avis`);
}

console.log('--- Lot Confiance : rémunération, signalements, détection des arnaques');
{
  const corps = { ...LIEU, titre: `Agent commercial ${t}`, description: 'Prospection et suivi des clients.', duree: '12 mois',
    location: 'Conakry', date_debut: today, date_fin: fin, type: 'emploi' };
  check('Rémunération manquante -> refusée', await call('POST', '/offre', { token: tEnt, body: { ...corps, remuneration: undefined } }), 422);
  check('Stage « non rémunéré » réservé aux stages', await call('POST', '/offre', { token: tEnt, body: { ...corps, remuneration: 'non_remunere' } }), 422);
  check('Fourchette inversée -> refusée', await call('POST', '/offre', { token: tEnt, body: {
    ...corps, remuneration: 'montant', salaire: 3000000, salaire_max: 1000000, devise: 'GNF', salaire_periode: 'mois' } }), 422);
  const fourchette = check('Offre avec fourchette de salaire', await call('POST', '/offre', { token: tEnt, body: {
    ...corps, remuneration: 'montant', salaire: 2000000, salaire_max: 3000000, devise: 'GNF', salaire_periode: 'mois' } }), 201);
  const f = fourchette.body?.offre ?? {};
  const fOk = f.remuneration === 'montant' && Number(f.salaire_max) === 3000000 && f.salaire_periode === 'mois' && fourchette.body?.en_verification === false;
  fOk ? ok++ : ko++; console.log(`${fOk ? '✅' : '❌'} Fourchette, période et publication directe`);

  const suspecte = check('Offre qui demande des frais de dossier', await call('POST', '/offre', { token: tEnt, body: {
    ...corps, titre: `Caissier ${t}`, description: 'Frais de dossier de 100 000 GNF à payer avant l\'entretien.' } }), 201);
  const sId = suspecte.body?.offre?.id;
  const sOk = suspecte.body?.en_verification === true && suspecte.body?.offre?.moderation === 'en_verification' && !('moderation_motif' in (suspecte.body?.offre ?? {}));
  sOk ? ok++ : ko++; console.log(`${sOk ? '✅' : '❌'} Offre suspecte mise en vérification (motif caché à l'entreprise)`);
  check('Offre en vérification : page publique introuvable', await call('GET', `/public/offres/${sId}`), 404);
  check('Offre en vérification : candidature impossible', await callForm('/postuler', tEtu, { offre_id: String(sId), lettre_motivation: 'Je suis très motivé par ce poste de caissier.' }), 404);
  const aVerifier = check('Admin -> offres à vérifier', await call('GET', '/admin/signalements', { token: tAdm }), 200);
  const trouvee = (aVerifier.body?.offres ?? []).find((o) => o.id === sId);
  const tOk = trouvee?.moderation_motif?.includes('frais de dossier');
  tOk ? ok++ : ko++; console.log(`${tOk ? '✅' : '❌'} L'admin voit le motif de la détection`);
  check('Entreprise -> page admin des signalements refusée', await call('GET', '/admin/signalements', { token: tEnt }), 403);

  const fId = f.id;
  check('Signaler sans connexion -> refusé', await call('POST', `/offres/${fId}/signaler`, { body: { motif: 'demande_argent' } }), 401);
  check('Signaler sa propre offre -> refusé', await call('POST', `/offres/${fId}/signaler`, { token: tEnt, body: { motif: 'demande_argent' } }), 403);
  check('Signaler : motif « autre » sans précision -> refusé', await call('POST', `/offres/${fId}/signaler`, { token: tEtu, body: { motif: 'autre' } }), 422);
  check('Étudiant -> signaler une offre', await call('POST', `/offres/${fId}/signaler`, { token: tEtu, body: { motif: 'demande_argent', precision: 'On m\'a demandé de payer.' } }), 201);
  check('Signaler deux fois -> refusé', await call('POST', `/offres/${fId}/signaler`, { token: tEtu, body: { motif: 'demande_argent' } }), 409);
  const signalee = (await call('GET', '/admin/signalements', { token: tAdm })).body?.offres?.find((o) => o.id === fId);
  const enLigne = signalee?.moderation === 'publiee' && signalee?.signalements?.length === 1;
  enLigne ? ok++ : ko++; console.log(`${enLigne ? '✅' : '❌'} 1 signalement : l'offre reste en ligne et apparaît chez l'admin`);

  check('Étudiant -> décider à la place de l\'admin refusé', await call('POST', `/admin/signalements/${sId}/decision`, { token: tEtu, body: { decision: 'retablir' } }), 403);
  check('Admin -> décision inconnue refusée', await call('POST', `/admin/signalements/${sId}/decision`, { token: tAdm, body: { decision: 'effacer' } }), 422);
  check('Admin -> retirer l\'offre suspecte', await call('POST', `/admin/signalements/${sId}/decision`, { token: tAdm, body: { decision: 'retirer' } }), 200);
  check('Admin -> rétablir l\'offre signalée', await call('POST', `/admin/signalements/${fId}/decision`, { token: tAdm, body: { decision: 'retablir' } }), 200);
  const traitees = check('Admin -> décisions prises', await call('GET', '/admin/signalements?vue=traitees', { token: tAdm }), 200);
  const dOk = ['retirer', 'retablir'].every((d) => (traitees.body?.offres ?? []).some((o) => o.moderation_decision === d && [sId, fId].includes(o.id)));
  dOk ? ok++ : ko++; console.log(`${dOk ? '✅' : '❌'} Les deux décisions apparaissent dans « Traités »`);
  check('Offre rétablie : de nouveau publique', await call('GET', `/public/offres/${fId}`), 200);

  check('Étudiant -> liste des signaux refusée', await call('GET', '/admin/signaux-arnaque', { token: tEtu }), 403);
  const signaux = check('Admin -> liste des signaux d\'arnaque', await call('GET', '/admin/signaux-arnaque', { token: tAdm }), 200);
  const pub = await call('GET', '/parametres');
  const caches = Array.isArray(signaux.body?.signaux) && !('signaux_arnaque' in (pub.body ?? {}));
  caches ? ok++ : ko++; console.log(`${caches ? '✅' : '❌'} Les signaux ne sont jamais dans les paramètres publics`);
  check('Admin -> signal trop court refusé', await call('PUT', '/admin/signaux-arnaque', { token: tAdm, body: { signaux: ['ab'] } }), 422);
  check('Admin -> enregistrer la liste des signaux', await call('PUT', '/admin/signaux-arnaque', { token: tAdm, body: { signaux: signaux.body?.signaux ?? [] } }), 200);

  check('Supprimer l\'offre suspecte', await call('DELETE', `/offre/${sId}`, { token: tEnt }), 200);
  check('Supprimer l\'offre à fourchette', await call('DELETE', `/offre/${fId}`, { token: tEnt }), 200);
}

console.log('--- Offres : pays, télétravail, devise');
const teletravail = check('Offre en télétravail sans ville', await call('POST', '/offre', { token: tEnt, body: {
  titre: `Développeur à distance ${t}`, description: 'Mission à distance', duree: '6 mois', pays: 'Sénégal', mode_travail: 'teletravail',
  remuneration: 'montant', salaire: 250000, devise: 'XOF', salaire_periode: 'mission', date_debut: today, date_fin: fin, type: 'freelance',
} }), 201);
const tt = teletravail.body?.offre ?? {};
const ttOk = tt.mode_travail === 'teletravail' && tt.pays === 'Sénégal' && tt.devise === 'XOF' && !tt.location;
ttOk ? ok++ : ko++; console.log(`${ttOk ? '✅' : '❌'} Pays, mode et devise enregistrés`);
check('Offre sur site sans ville -> refusée', await call('POST', '/offre', { token: tEnt, body: {
  titre: `Sans ville ${t}`, description: 'X', duree: '1 mois', pays: 'Sénégal', mode_travail: 'sur_site', date_debut: today, date_fin: fin,
} }), 422);
check('Offre : pays inconnu, mode inconnu, salaire sans devise -> refusée', await call('POST', '/offre', { token: tEnt, body: {
  titre: `Invalide ${t}`, description: 'X', duree: '1 mois', location: 'X', pays: 'Atlantide', mode_travail: 'lune', salaire: 1000, date_debut: today, date_fin: fin,
} }), 422);
const publiques = await call('GET', '/offre');
const visible = (publiques.body ?? []).some((o) => o.id === tt.id);
visible ? ok++ : ko++; console.log(`${visible ? '✅' : '❌'} Offre visible tant que l'entreprise est validée`);
console.log('--- Bloquer / débloquer une entreprise (admin)');
check('Admin -> « Refuser » une entreprise validée renvoie vers « Bloquer »', await call('PUT', `/refuserentreprise/${userEnt?.id}`, { token: tAdm, body: { motif: 'Test' } }), 422);
check('Admin -> bloquer sans motif refusé', await call('PUT', `/admin/entreprises/${userEnt?.id}/bloquer`, { token: tAdm, body: {} }), 422);
check('Entreprise -> bloquer un compte refusé', await call('PUT', `/admin/entreprises/${userEnt?.id}/bloquer`, { token: tEnt, body: { motif: 'Test de blocage interdit.' } }), 403);
check('Admin -> bloquer l\'entreprise (motif)', await call('PUT', `/admin/entreprises/${userEnt?.id}/bloquer`, { token: tAdm, body: { motif: 'Test de blocage : offres à vérifier.' } }), 200);
const apresBlocage = await call('GET', '/offre');
const cachee = !(apresBlocage.body ?? []).some((o) => o.entreprise_id === tt.entreprise_id);
cachee ? ok++ : ko++; console.log(`${cachee ? '✅' : '❌'} Offres d'une entreprise bloquée retirées de la liste publique`);
const coupee = check('Entreprise bloquée : session ouverte coupée', await call('GET', '/entreprise/me/offres', { token: tEnt }), 403);
const coupeeOk = coupee.body?.statut_entreprise === 'bloque';
coupeeOk ? ok++ : ko++; console.log(`${coupeeOk ? '✅' : '❌'} Le site reçoit le statut « bloque » pour fermer la session`);
remettreLimites();
// Mot de passe changé plus haut (« Mot de passe oublié ») : on se connecte avec le nouveau
const refusBloque = check('Entreprise bloquée : connexion refusée', await call('POST', '/login', { body: { email: ent.email, password: nouveau, espace: 'pro' } }), 403);
const motifVu = refusBloque.body?.statut_entreprise === 'bloque' && (refusBloque.body?.error ?? '').includes('offres à vérifier');
motifVu ? ok++ : ko++; console.log(`${motifVu ? '✅' : '❌'} Le motif du blocage est affiché à la connexion`);
check('Admin -> débloquer l\'entreprise', await call('PUT', `/admin/entreprises/${userEnt?.id}/debloquer`, { token: tAdm }), 200);
check('Admin -> débloquer une entreprise non bloquée refusé', await call('PUT', `/admin/entreprises/${userEnt?.id}/debloquer`, { token: tAdm }), 422);
const apresDeblocage = await call('GET', '/offre');
const revenue = (apresDeblocage.body ?? []).some((o) => o.id === tt.id);
revenue ? ok++ : ko++; console.log(`${revenue ? '✅' : '❌'} Offres de nouveau visibles après le déblocage`);
check('Entreprise débloquée : accès rendu', await call('GET', '/entreprise/me/offres', { token: tEnt }), 200);

console.log('--- Suivi des stages (convention, points d\'étape, évaluation, attestation)');
{
  const pdfOk = async (label, chemin, token) => {
    const r = await fetch(API + chemin, { headers: { Authorization: `Bearer ${token}` } });
    const octets = Buffer.from(await r.arrayBuffer());
    const bon = r.status === 200 && octets.subarray(0, 4).toString() === '%PDF';
    bon ? ok++ : ko++; console.log(`${bon ? '✅' : '❌'} [${r.status}] ${label} (${octets.length} octets)`);
  };

  const liste = check('Stagiaire -> ses dossiers de stage', await call('GET', '/stages', { token: tEtu }), 200);
  const dossier = (liste.body ?? []).find((s) => s.offre?.id === offreId);
  const ouvert = !!dossier && dossier.statut === 'convention';
  ouvert ? ok++ : ko++; console.log(`${ouvert ? '✅' : '❌'} Candidature acceptée à un stage -> dossier ouvert`);
  const sid = dossier?.id;

  const vueEnt = check('Entreprise -> voir le dossier', await call('GET', `/stages/${sid}`, { token: tEnt }), 200);
  const manque = (vueEnt.body?.champs_manquants ?? []).includes('tuteur_nom') && vueEnt.body?.a_faire === 'Compléter la convention';
  manque ? ok++ : ko++; console.log(`${manque ? '✅' : '❌'} Convention pré-remplie avec l'offre, tuteur à compléter`);
  const prive = vueEnt.body?.stagiaire && !('sexe' in vueEnt.body.stagiaire) && !('date_naissance' in vueEnt.body.stagiaire);
  prive ? ok++ : ko++; console.log(`${prive ? '✅' : '❌'} Ni genre ni date de naissance du stagiaire pour l'entreprise`);
  check('Admin -> dossier d\'un autre : introuvable', await call('GET', `/stages/${sid}`, { token: tAdm }), 404);

  check('Stagiaire -> valider une convention incomplète refusé', await call('POST', `/stages/${sid}/convention/valider`, { token: tEtu }), 422);
  check('Stagiaire -> modifier la convention refusé', await call('PUT', `/stages/${sid}/convention`, { token: tEtu, body: { lieu: 'X' } }), 404);
  const convention = {
    date_debut: today, date_fin: today, lieu: 'Siège, Kaloum', horaires: '8 h – 17 h, du lundi au vendredi',
    gratification: 500000, devise: 'GNF', missions: 'Développer une API Laravel.\nÉcrire les tests.',
    tuteur_nom: 'Mamadou Bah', tuteur_fonction: 'Lead développeur', tuteur_email: 'tuteur@exemple.com',
  };
  check('Convention : fin avant le début refusée', await call('PUT', `/stages/${sid}/convention`, { token: tEnt, body: { ...convention, date_fin: '2020-01-01' } }), 422);
  check('Entreprise -> compléter la convention', await call('PUT', `/stages/${sid}/convention`, { token: tEnt, body: convention }), 200);
  check('Entreprise -> valider sans nom du signataire refusé', await call('POST', `/stages/${sid}/convention/valider`, { token: tEnt }), 422);
  check('Entreprise -> valider la convention', await call('POST', `/stages/${sid}/convention/valider`, { token: tEnt, body: { signataire: 'Fatoumata Diallo, DRH' } }), 200);
  await pdfOk('Stagiaire -> convention PDF (projet)', `/stages/${sid}/convention/pdf`, tEtu);
  check('Point d\'étape avant la validation refusé', await call('POST', `/stages/${sid}/suivis`, { token: tEtu, body: { titre: 'S1', contenu: 'x' } }), 422);

  const fin2 = check('Stagiaire -> valider la convention', await call('POST', `/stages/${sid}/convention/valider`, { token: tEtu }), 200);
  const enCours = fin2.body?.stage?.statut === 'en_cours';
  enCours ? ok++ : ko++; console.log(`${enCours ? '✅' : '❌'} Deux validations -> stage en cours`);
  check('Convention validée : plus modifiable', await call('PUT', `/stages/${sid}/convention`, { token: tEnt, body: convention }), 422);
  await pdfOk('Entreprise -> convention PDF validée', `/stages/${sid}/convention/pdf`, tEnt);

  const pe = check('Stagiaire -> point d\'étape', await call('POST', `/stages/${sid}/suivis`, { token: tEtu, body: { titre: 'Semaine 1', contenu: 'Installation du projet, premières routes.' } }), 201);
  const suiviId = pe.body?.stage?.suivis?.[0]?.id;
  check('Entreprise -> écrire un point d\'étape refusé', await call('POST', `/stages/${sid}/suivis`, { token: tEnt, body: { titre: 'X', contenu: 'X' } }), 404);
  check('Tuteur -> commenter le point d\'étape', await call('PUT', `/stages/${sid}/suivis/${suiviId}/commentaire`, { token: tEnt, body: { commentaire: 'Bon début, pense aux tests.' } }), 200);
  check('Stagiaire -> commenter refusé', await call('PUT', `/stages/${sid}/suivis/${suiviId}/commentaire`, { token: tEtu, body: { commentaire: 'x' } }), 404);

  check('Attestation avant l\'évaluation refusée', await call('GET', `/stages/${sid}/attestation/pdf`, { token: tEtu }), 422);
  const notes = { qualite_travail: 4, autonomie: 3, integration: 4, assiduite: 4, progression: 3 };
  check('Évaluation : fin réelle dans le futur refusée', await call('POST', `/stages/${sid}/evaluation`, { token: tEnt, body: { date_fin_effective: fin, notes, appreciation: 'Très bien.', recommande: true } }), 422);
  check('Évaluation : critère manquant refusé', await call('POST', `/stages/${sid}/evaluation`, { token: tEnt, body: { date_fin_effective: today, notes: { autonomie: 3 }, appreciation: 'x', recommande: true } }), 422);
  check('Stagiaire -> s\'évaluer refusé', await call('POST', `/stages/${sid}/evaluation`, { token: tEtu, body: { date_fin_effective: today, notes, appreciation: 'x', recommande: true } }), 404);
  const ev = check('Entreprise -> évaluer le stage', await call('POST', `/stages/${sid}/evaluation`, { token: tEnt, body: { date_fin_effective: today, notes, appreciation: 'Stagiaire sérieux et curieux.', recommande: true } }), 200);
  const code = ev.body?.stage?.attestation_code;
  const codeOk = /^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/.test(code ?? '');
  codeOk ? ok++ : ko++; console.log(`${codeOk ? '✅' : '❌'} Code d'attestation émis (${code})`);
  await pdfOk('Stagiaire -> attestation PDF', `/stages/${sid}/attestation/pdf`, tEtu);

  const verif = check('Vérification publique de l\'attestation', await call('GET', `/public/attestations/${code}`), 200);
  const verifOk = verif.body?.valide === true && verif.body?.entreprise && !('evaluation' in verif.body);
  verifOk ? ok++ : ko++; console.log(`${verifOk ? '✅' : '❌'} Vérification : identité du stage sans l'évaluation`);
  check('Code minuscule et sans tirets accepté', await call('GET', `/public/attestations/${(code ?? '').replace(/-/g, '').toLowerCase()}`), 200);
  check('Faux code -> introuvable', await call('GET', '/public/attestations/ABCD-EFGH-JKLM'), 404);
  check('Stage évalué : annulation refusée', await call('POST', `/stages/${sid}/annuler`, { token: tEtu, body: { motif: 'test' } }), 422);

  const mesCand = await call('GET', '/mes-candidatures', { token: tEtu });
  const lien = JSON.stringify(mesCand.body).includes(`"stage":{"id":${sid}`);
  lien ? ok++ : ko++; console.log(`${lien ? '✅' : '❌'} La candidature acceptée mène au dossier de stage`);
}

console.log('--- Tableau de bord d\'impact (admin)');
{
  check('Impact : réservé à l\'admin', await call('GET', '/admin/impact', { token: tEtu }), 403);
  check('Impact : période inconnue refusée', await call('GET', '/admin/impact?periode=7', { token: tAdm }), 422);
  const imp = check('Admin -> tableau de bord d\'impact', await call('GET', '/admin/impact?periode=tout', { token: tAdm }), 200);
  const c = imp.body?.chiffres ?? {};
  const coherent = c.placements >= 3 && c.candidatures >= c.placements && c.delai_moyen_jours !== null && (imp.body?.evolution ?? []).length === 12
    && Object.keys(imp.body?.placements_par_nature ?? {}).length >= 2;
  coherent ? ok++ : ko++; console.log(`${coherent ? '✅' : '❌'} Chiffres cohérents (${c.placements} placements, délai ${c.delai_moyen_jours} j, 12 mois)`);
  const sansNom = !JSON.stringify(imp.body).includes(etu.nom) && !JSON.stringify(imp.body).includes(etu.email);
  sansNom ? ok++ : ko++; console.log(`${sansNom ? '✅' : '❌'} Aucune donnée nominative`);
}

console.log('--- Compte administrateur garanti au démarrage (admin:assurer)');
{
  const artisan = fileURLToPath(new URL('../artisan', import.meta.url));
  const assurer = (email, password) => {
    try {
      return { code: 0, sortie: execFileSync(PHP, ['-d', 'error_reporting=24575', artisan, 'admin:assurer'], {
        encoding: 'utf8', env: { ...process.env, ADMIN_EMAIL: email, ADMIN_PASSWORD: password } }) };
    } catch (e) { return { code: e.status, sortie: `${e.stdout ?? ''}${e.stderr ?? ''}` }; }
  };
  const adminMail = `admin.assure.${t}@test.gn`;
  const court = assurer(adminMail, 'court');
  const r1 = court.code === 1 && court.sortie.includes('12 caractères');
  r1 ? ok++ : ko++; console.log(`${r1 ? '✅' : '❌'} Mot de passe trop court -> refusé`);
  const cree = assurer(adminMail, 'AdminPreprod!2026');
  const r2 = cree.code === 0 && cree.sortie.includes('Administrateur créé');
  r2 ? ok++ : ko++; console.log(`${r2 ? '✅' : '❌'} Admin absent -> créé (${cree.sortie.trim()})`);
  const encore = assurer(adminMail, 'AutreMotDePasse!99');
  const r3 = encore.code === 0 && encore.sortie.includes('présent');
  r3 ? ok++ : ko++; console.log(`${r3 ? '✅' : '❌'} Admin existant -> laissé tel quel (mot de passe inchangé)`);
  check('Le nouvel admin se connecte au back-office (code envoyé)', await call('POST', '/login', { body: { email: adminMail, password: 'AdminPreprod!2026', espace: 'admin' } }), 202);
  check('Ancien mot de passe conservé : le second est refusé', await call('POST', '/login', { body: { email: adminMail, password: 'AutreMotDePasse!99', espace: 'admin' } }), 401);
  const role = assurer(etu.email, 'AdminPreprod!2026');
  const r4 = role.code === 1 && role.sortie.includes('rôle');
  r4 ? ok++ : ko++; console.log(`${r4 ? '✅' : '❌'} Adresse déjà utilisée par un candidat -> refusée (pas de promotion silencieuse)`);
  const params = await call('GET', '/parametres');
  const envOk = typeof params.body?.environnement === 'string';
  envOk ? ok++ : ko++; console.log(`${envOk ? '✅' : '❌'} Paramètres : environnement exposé au front (${params.body?.environnement})`);
}

console.log('--- Petits boulots : vérification d\'identité (A3.1)');
{
  const etat0 = check('Candidat -> état de sa vérification', await call('GET', '/identite', { token: tEtu }), 200);
  const vide = etat0.body?.verification === null && !!etat0.body?.types?.cni;
  vide ? ok++ : ko++; console.log(`${vide ? '✅' : '❌'} Aucune vérification au départ, types de pièce proposés`);
  check('Pièce sans recto -> refusée', await callForm('/identite', tEtu, { type_piece: 'cni', telephone: '+224 620 11 22 33' }), 422);
  check('Pièce au mauvais format -> refusée', await callForm('/identite', tEtu, { type_piece: 'cni', recto: texte(), telephone: '+224 620 11 22 33' }), 422);
  check('Candidat -> envoyer sa pièce d\'identité', await callForm('/identite', tEtu, { type_piece: 'passeport', recto: pdf(), telephone: '+224 620 11 22 33' }), 201);
  check('Deuxième envoi pendant la vérification -> refusé', await callForm('/identite', tEtu, { type_piece: 'cni', recto: pdf() }), 409);
  check('Entreprise -> vérification d\'identité réservée aux candidats', await call('GET', '/identite', { token: tEnt }), 403);

  const liste = check('Admin -> pièces à vérifier', await call('GET', '/admin/identites?statut=en_attente', { token: tAdm }), 200);
  const piece = (liste.body?.identites ?? []).find((v) => v.personne?.email === etu.email);
  const sansChemin = !!piece && !JSON.stringify(liste.body).includes('identites/');
  sansChemin ? ok++ : ko++; console.log(`${sansChemin ? '✅' : '❌'} L'admin voit la pièce et la personne, sans chemin de fichier`);
  const ouvrir = async (token) => (await fetch(`${API}/admin/identites/${piece?.id}/recto`, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } })).status;
  const [stEtu, stAdm] = [await ouvrir(tEtu), await ouvrir(tAdm)];
  const acces = stEtu === 403 && stAdm === 200;
  acces ? ok++ : ko++; console.log(`${acces ? '✅' : '❌'} Seul l'admin ouvre la pièce (candidat ${stEtu}, admin ${stAdm})`);
  check('Admin -> refuser sans motif -> refusé', await call('PUT', `/admin/identites/${piece?.id}/refuser`, { token: tAdm, body: {} }), 422);
  check('Admin -> valider l\'identité', await call('PUT', `/admin/identites/${piece?.id}/valider`, { token: tAdm }), 200);
  const etat1 = await call('GET', '/identite', { token: tEtu });
  const verifiee = etat1.body?.verification?.statut === 'verifiee' && etat1.body?.telephone_requis === false;
  verifiee ? ok++ : ko++; console.log(`${verifiee ? '✅' : '❌'} Identité vérifiée, téléphone enregistré dans le profil`);
  const exp = await call('GET', '/compte/export', { token: tEtu });
  const expId = exp.body?.verification_identite?.statut === 'verifiee' && !JSON.stringify(exp.body).includes('identites/');
  expId ? ok++ : ko++; console.log(`${expId ? '✅' : '❌'} « Mes données » contient la vérification, sans le fichier`);
}

console.log('--- Petits boulots : publication, vérification, page publique, blocage (A3.2)');
{
  const dans3j = (h) => { const d = new Date(Date.now() + 3 * 86400000); d.setUTCHours(h, 0, 0, 0); return d.toISOString(); };
  const mission = {
    titre: 'Aide pour un déménagement', description: 'Porter des cartons du 2e étage jusqu\'au camion, samedi matin, à Kaloum.',
    categorie: 'demenagement', pays: 'Guinée', ville: 'Conakry', quartier: 'Kaloum', debut_le: dans3j(8), fin_le: dans3j(12),
    nombre_personnes: 2, salaire: 100000, devise: 'GNF', salaire_periode: 'mission',
  };
  const mes0 = check('Candidat vérifié -> mes petits boulots', await call('GET', '/petits-boulots/mes', { token: tEtu }), 200);
  mes0.body?.identite_verifiee === true ? ok++ : ko++; console.log(`${mes0.body?.identite_verifiee === true ? '✅' : '❌'} Identité vérifiée : la publication est ouverte`);
  check('Petit boulot sans montant -> refusé', await call('POST', '/petits-boulots', { token: tEtu, body: { ...mission, salaire: null } }), 422);
  check('Petit boulot de plus de 30 jours -> refusé', await call('POST', '/petits-boulots', { token: tEtu, body: { ...mission, fin_le: new Date(Date.now() + 40 * 86400000).toISOString() } }), 422);
  check('Admin -> publier un petit boulot refusé', await call('POST', '/petits-boulots', { token: tAdm, body: mission }), 403);
  const pub = check('Candidat -> publier sa première mission', await call('POST', '/petits-boulots', { token: tEtu, body: mission }), 201);
  const idPb = pub.body?.petit_boulot?.id;
  pub.body?.en_verification === true ? ok++ : ko++; console.log(`${pub.body?.en_verification === true ? '✅' : '❌'} Première mission : vérifiée par l'admin avant la mise en ligne`);
  check('Première mission pas encore publique', await call('GET', `/public/offres/${idPb}`), 404);
  const sig = check('Admin -> petits boulots à vérifier', await call('GET', '/admin/signalements', { token: tAdm }), 200);
  const aVerifier = (sig.body?.offres ?? []).find((o) => o.id === idPb);
  aVerifier?.particulier?.premiere_mission === true ? ok++ : ko++; console.log(`${aVerifier?.particulier?.premiere_mission === true ? '✅' : '❌'} L'admin voit la personne et « première mission »`);
  check('Admin -> mettre en ligne', await call('POST', `/admin/signalements/${idPb}/decision`, { token: tAdm, body: { decision: 'retablir' } }), 200);
  const pageP = check('Petit boulot public', await call('GET', `/public/offres/${idPb}`), 200);
  const discret = !!pageP.body?.publie_par?.identite_verifiee && /^\S+ \S\.$/.test(pageP.body?.publie_par?.nom ?? '') && !JSON.stringify(pageP.body).includes(etu.email);
  discret ? ok++ : ko++; console.log(`${discret ? '✅' : '❌'} Page publique : « Identité vérifiée », prénom et initiale, sans email`);
  check('Ancien formulaire de candidature -> refusé pour un petit boulot', await call('POST', '/postuler', { token: tEtu, body: { offre_id: idPb, lettre_motivation: 'Je suis disponible samedi matin.' } }), 422);
  check('Modifier sa mission', await call('PUT', `/petits-boulots/${idPb}`, { token: tEtu, body: { ...mission, nombre_personnes: 3 } }), 200);
  check('Entreprise -> modifier le petit boulot d\'un autre refusé', await call('PUT', `/petits-boulots/${idPb}`, { token: tEnt, body: mission }), 404);
  const pubEnt = check('Entreprise validée -> publier un petit boulot sans pièce', await call('POST', '/petits-boulots', { token: tEnt, body: { ...mission, titre: 'Saisie de fiches clients' } }), 201);
  pubEnt.body?.en_verification === false ? ok++ : ko++; console.log(`${pubEnt.body?.en_verification === false ? '✅' : '❌'} Entreprise : en ligne tout de suite`);
  check('Entreprise -> retirer son petit boulot', await call('DELETE', `/petits-boulots/${pubEnt.body?.petit_boulot?.id}`, { token: tEnt }), 200);

  const etus = await call('GET', '/etudiantliste', { token: tAdm });
  const idEtu = (etus.body?.liste_des_etudiants ?? []).find((u) => u.email === etu.email)?.id;
  check('Bloquer un candidat sans motif -> refusé', await call('PUT', `/admin/candidats/${idEtu}/bloquer`, { token: tAdm, body: {} }), 422);
  check('Admin -> bloquer le candidat', await call('PUT', `/admin/candidats/${idEtu}/bloquer`, { token: tAdm, body: { motif: 'Annonces trompeuses signalées.' } }), 200);
  const coupe = check('Candidat bloqué -> session coupée', await call('GET', '/petits-boulots/mes', { token: tEtu }), 403);
  coupe.body?.compte_bloque === true ? ok++ : ko++; console.log(`${coupe.body?.compte_bloque === true ? '✅' : '❌'} Réponse « compte bloqué » avec le motif`);
  check('Petit boulot d\'un compte bloqué caché', await call('GET', `/public/offres/${idPb}`), 404);
  check('Admin -> débloquer le candidat', await call('PUT', `/admin/candidats/${idEtu}/debloquer`, { token: tAdm }), 200);
  check('Candidat débloqué -> accès rendu', await call('GET', '/petits-boulots/mes', { token: tEtu }), 200);
  check('Petit boulot de nouveau public', await call('GET', `/public/offres/${idPb}`), 200);
  check('Candidat -> retirer sa mission', await call('DELETE', `/petits-boulots/${idPb}`, { token: tEtu }), 200);
}

console.log('--- Petits boulots : répondre, retenir, numéros, désistement (A3.3)');
{
  const dans3j = (h) => { const d = new Date(Date.now() + 3 * 86400000); d.setUTCHours(h, 0, 0, 0); return d.toISOString(); };
  const pub = check('Entreprise -> publier un petit boulot', await call('POST', '/petits-boulots', { token: tEnt, body: {
    titre: 'Distribution de prospectus', description: 'Distribuer des prospectus devant le marché de Madina, samedi matin.',
    categorie: 'evenementiel', pays: 'Guinée', ville: 'Conakry', debut_le: dans3j(8), fin_le: dans3j(12),
    nombre_personnes: 1, salaire: 50000, devise: 'GNF', salaire_periode: 'mission' } }), 201);
  const idPb = pub.body?.petit_boulot?.id;
  check('Répondre sans message -> refusé', await callForm(`/petits-boulots/${idPb}/postuler`, tEtu, { message: 'Court' }), 422);
  check('Candidat -> répondre (court message, sans CV)', await callForm(`/petits-boulots/${idPb}/postuler`, tEtu,
    { message: 'Bonjour, je suis disponible samedi matin et je connais bien le quartier.' }), 201);
  check('Répondre deux fois -> refusé', await callForm(`/petits-boulots/${idPb}/postuler`, tEtu,
    { message: 'Bonjour, je suis disponible samedi matin et je connais bien le quartier.' }), 409);
  const liste = check('Entreprise -> lire les réponses', await call('GET', `/petits-boulots/${idPb}/reponses`, { token: tEnt }), 200);
  const rep = liste.body?.reponses?.[0];
  const masque = rep && rep.telephone === null && /^\S+ \S\.$/.test(rep.nom ?? '');
  masque ? ok++ : ko++; console.log(`${masque ? '✅' : '❌'} Avant « Retenir » : prénom et initiale, pas de téléphone`);
  check('Candidat -> lire les réponses d\'un autre refusé', await call('GET', `/petits-boulots/${idPb}/reponses`, { token: tEtu }), [403, 404]);
  check('Entreprise -> retenir', await call('PUT', `/petits-boulots/reponses/${rep?.id}/retenir`, { token: tEnt }), 200);
  const suivi = check('Candidat -> ses candidatures', await call('GET', '/candidature', { token: tEtu }), 200);
  const contact = (suivi.body ?? []).find((c) => Number(c.offre_id) === idPb)?.contact;
  contact?.telephone ? ok++ : ko++; console.log(`${contact?.telephone ? '✅' : '❌'} Retenu : le candidat voit le téléphone de contact`);
  check('Terminer avant le début -> refusé', await call('PUT', `/petits-boulots/reponses/${rep?.id}/terminer`, { token: tEnt }), 422);
  check('Se désister sans motif -> refusé', await call('PUT', `/petits-boulots/candidatures/${rep?.id}/desister`, { token: tEtu, body: {} }), 422);
  check('Candidat -> se désister avec un motif', await call('PUT', `/petits-boulots/candidatures/${rep?.id}/desister`, { token: tEtu, body: { motif: 'Je ne suis plus disponible samedi.' } }), 200);
  check('Entreprise -> retirer la mission', await call('DELETE', `/petits-boulots/${idPb}`, { token: tEnt }), 200);
}

console.log('--- Respect du candidat : date limite, clôture, alerte');
{
  const hier = new Date(Date.now() - 864e5).toISOString().slice(0, 10);
  const corpsCl = { ...LIEU, titre: `Stage clôture ${t}`, description: 'Offre à clôturer', duree: '2 mois', location: 'Conakry', date_debut: fin, date_fin: fin };
  check('Date limite de candidature dans le passé -> refusée', await call('POST', '/offre', { token: tEnt, body: { ...corpsCl, date_limite_candidature: hier } }), 422);
  const oCl = check('Créer une offre avec une date limite', await call('POST', '/offre', { token: tEnt, body: { ...corpsCl, date_limite_candidature: today } }), 201);
  const idCl = oCl.body.offre?.id;
  const ouverte = oCl.body.offre?.candidatures_closes === false && String(oCl.body.offre?.date_limite_candidature ?? '').startsWith(today);
  ouverte ? ok++ : ko++; console.log(`${ouverte ? '✅' : '❌'} Date limite enregistrée, candidatures ouvertes`);
  check('Étudiant postule avant la clôture', await callForm('/postuler', tEtu, { offre_id: String(idCl), lettre_motivation: lettre, cv: pdf() }), [200, 201]);
  check('Étudiant -> clôturer refusé', await call('POST', `/offre/${idCl}/cloturer`, { token: tEtu }), 403);
  const cl = check('Entreprise -> clôturer les candidatures', await call('POST', `/offre/${idCl}/cloturer`, { token: tEnt }), 200);
  const msgCl = String(cl.body?.message ?? '').includes('7 jours');
  msgCl ? ok++ : ko++; console.log(`${msgCl ? '✅' : '❌'} Message : 7 jours pour répondre`);
  check('Clôturer une deuxième fois -> refusé', await call('POST', `/offre/${idCl}/cloturer`, { token: tEnt }), 422);
  const pubCl = await call('GET', `/public/offres/${idCl}`);
  pubCl.body?.candidatures_closes === true ? ok++ : ko++; console.log(`${pubCl.body?.candidatures_closes === true ? '✅' : '❌'} Page publique : candidatures closes`);
  const etuCl = check('Postuler après la clôture -> refusé', await callForm('/postuler', tEtu, { offre_id: String(idCl), lettre_motivation: lettre, cv: pdf() }), 422);
  const msgClos = JSON.stringify(etuCl.body ?? '').includes('closes');
  msgClos ? ok++ : ko++; console.log(`${msgClos ? '✅' : '❌'} Message : candidatures closes`);
  const retard = check('Entreprise -> candidatures en attente depuis 10 jours', await call('GET', '/entreprise/me/candidatures/en-retard', { token: tEnt }), 200);
  const retardOk = Number.isInteger(retard.body?.total) && retard.body?.jours === 10;
  retardOk ? ok++ : ko++; console.log(`${retardOk ? '✅' : '❌'} Alerte : total et seuil de 10 jours`);
  const mesCl = await call('GET', '/entreprise/me/offres', { token: tEnt });
  const compteOk = Array.isArray(mesCl.body) && mesCl.body.every((o) => 'candidatures_en_retard_count' in o);
  compteOk ? ok++ : ko++; console.log(`${compteOk ? '✅' : '❌'} Mes offres : nombre de candidatures en retard`);
  check('Supprimer l\'offre clôturée (le candidat est prévenu)', await call('DELETE', `/offre/${idCl}`, { token: tEnt }), 200);

  // Lot 2.2 : réactivité (taux et délai de réponse)
  const reac = check('Entreprise -> sa réactivité', await call('GET', '/entreprise/me/reactivite', { token: tEnt }), 200);
  const reacOk = reac.body?.minimum === 5 && Number.isInteger(reac.body?.candidatures_comptees) && 'score' in (reac.body ?? {});
  reacOk ? ok++ : ko++; console.log(`${reacOk ? '✅' : '❌'} Réactivité : score (ou nombre de candidatures comptées) et minimum de 5`);
  check('Étudiant -> réactivité d\'une entreprise refusé', await call('GET', '/entreprise/me/reactivite', { token: tEtu }), 403);
  const idEntPub = mesCl.body?.[0]?.entreprise_id;
  const pageEnt = check('Page publique de l\'entreprise', await call('GET', `/public/entreprises/${idEntPub}`), 200);
  const reacPub = 'reactivite' in (pageEnt.body ?? {});
  reacPub ? ok++ : ko++; console.log(`${reacPub ? '✅' : '❌'} Page publique : réactivité présente (null sous 5 candidatures)`);
  const listeReac = await call('GET', '/entrepriseliste', { token: tAdm });
  const colonneOk = (listeReac.body?.liste_des_entreprises ?? []).every((u) => 'reactivite' in u);
  colonneOk ? ok++ : ko++; console.log(`${colonneOk ? '✅' : '❌'} Back-office : réactivité de chaque entreprise`);
}

console.log('--- Lot C1 : compte cabinet et mandats');
check('Mandats avant le compte cabinet -> refusé', await call('GET', '/entreprise/me/mandats', { token: tEnt }), 403);
check('Activer le compte cabinet', await call('PUT', '/entreprise/me/cabinet', { token: tEnt, body: { actif: true } }), 200);
const mandatC1 = check('Créer un mandat (nouveau client)', await call('POST', '/entreprise/me/mandats', { token: tEnt,
  body: { nouveau_client: 'Client de test', poste: 'Comptable', nombre_postes: 2, type_contrat: 'cdi' } }), 201);
const idMandat = mandatC1.body?.mandat?.id;
const mandatOk = mandatC1.body?.mandat?.reference === 'M-1' && mandatC1.body?.mandat?.client?.nom === 'Client de test' && mandatC1.body?.mandat?.statut === 'ouvert';
mandatOk ? ok++ : ko++; console.log(`${mandatOk ? '✅' : '❌'} Mandat : référence M-1, client créé, statut ouvert`);
check('Mandat pourvu', await call('PUT', `/entreprise/me/mandats/${idMandat}`, { token: tEnt, body: { statut: 'pourvu' } }), 200);
const listeMandats = check('Liste des mandats', await call('GET', '/entreprise/me/mandats', { token: tEnt }), 200);
const listeOk = listeMandats.body?.mandats?.length === 1 && listeMandats.body?.clients?.length >= 1;
listeOk ? ok++ : ko++; console.log(`${listeOk ? '✅' : '❌'} Liste : le mandat et ses clients`);
check('Étudiant -> mandats refusé', await call('GET', '/entreprise/me/mandats', { token: tEtu }), 403);

console.log('--- Lot C2 : offre pour un client, client confidentiel');
const mandatC2 = await call('POST', '/entreprise/me/mandats', { token: tEnt, body: { nouveau_client: 'Client Très Secret', poste: 'Caissier' } });
const idMandatC2 = mandatC2.body?.mandat?.id;
check('Offre pour un mandat clôturé -> refusé', await call('POST', '/offre', { token: tEnt, body: { ...LIEU, titre: `Offre mandat clos ${t}`,
  description: 'Pour un client', duree: '1 mois', location: 'Conakry', date_debut: '2025-01-01', date_fin: '2025-02-01', mandat_id: idMandat } }), 422);
const offreC2 = check('Offre confidentielle pour un mandat', await call('POST', '/offre', { token: tEnt, body: { ...LIEU, titre: `Offre client secret ${t}`,
  description: 'Pour un client', duree: '1 mois', location: 'Conakry', date_debut: '2025-01-01', date_fin: '2025-02-01',
  mandat_id: idMandatC2, client_confidentiel: true } }), 201);
const pubC2 = check('Page publique de l\'offre confidentielle', await call('GET', `/public/offres/${offreC2.body?.offre?.id}`), 200);
const secretOk = pubC2.body?.pour_client?.confidentiel === true && !JSON.stringify(pubC2.body).includes('Client Très Secret');
secretOk ? ok++ : ko++; console.log(`${secretOk ? '✅' : '❌'} Client confidentiel : jamais nommé sur la page publique`);
const ficheC2 = check('Fiche du mandat : offres rattachées', await call('GET', `/entreprise/me/mandats/${idMandatC2}`, { token: tEnt }), 200);
const ficheOk = ficheC2.body?.mandat?.offres_count === 1 && ficheC2.body?.offres?.[0]?.client_confidentiel === true;
ficheOk ? ok++ : ko++; console.log(`${ficheOk ? '✅' : '❌'} Fiche du mandat : 1 offre, confidentielle`);

console.log('--- Lot C3 : liste courte, accord du candidat, avis du client');
{
  const oC3 = check('Offre ouverte pour le mandat', await call('POST', '/offre', { token: tEnt, body: { ...LIEU, titre: `Caissier pour client ${t}`,
    description: 'Pour un client du cabinet', duree: '6 mois', location: 'Conakry', date_debut: fin, date_fin: fin, mandat_id: idMandatC2 } }), 201);
  const idOC3 = oC3.body?.offre?.id;
  const candC3 = check('Étudiant postule à l\'offre du mandat', await callForm('/postuler', tEtu, { offre_id: String(idOC3), lettre_motivation: lettre, cv: pdf() }), [200, 201]);
  const fiche = await call('GET', `/entreprise/me/mandats/${idMandatC2}`, { token: tEnt });
  const idCandC3 = fiche.body?.candidatures_disponibles?.[0]?.id ?? candC3.body?.candidature?.id;
  const dispoOk = fiche.body?.candidatures_disponibles?.length === 1 && fiche.body?.lien_client?.actif === false;
  dispoOk ? ok++ : ko++; console.log(`${dispoOk ? '✅' : '❌'} Fiche : 1 candidature à présenter, pas encore de lien client`);
  const pres = check('Ajouter à la liste courte', await call('POST', `/entreprise/me/mandats/${idMandatC2}/presentations`, { token: tEnt,
    body: { candidature_id: idCandC3, note: 'Rigoureux, déjà caissier' } }), 201);
  const idPres = pres.body?.presentation?.id;
  check('Ajouter deux fois -> refusé', await call('POST', `/entreprise/me/mandats/${idMandatC2}/presentations`, { token: tEnt, body: { candidature_id: idCandC3 } }), 422);
  const lienC3 = check('Créer le lien du client', await call('POST', `/entreprise/me/mandats/${idMandatC2}/lien-client`, { token: tEnt }), 201);
  const jeton = String(lienC3.body?.url ?? '').split('/').pop();
  const avant = check('Client : liste courte avant l\'accord', await call('GET', `/public/mandat-client/${jeton}`), 200);
  const vide = avant.body?.presentations?.length === 0;
  vide ? ok++ : ko++; console.log(`${vide ? '✅' : '❌'} Sans accord, le client ne voit personne`);
  const mes = check('Étudiant -> demandes de présentation', await call('GET', '/presentations', { token: tEtu }), 200);
  const confOk = mes.body?.presentations?.[0]?.client_confidentiel === false && mes.body?.presentations?.[0]?.statut === 'en_attente_accord';
  confOk ? ok++ : ko++; console.log(`${confOk ? '✅' : '❌'} La demande est visible, en attente d'accord`);
  check('Entreprise -> accord à la place du candidat refusé', await call('PUT', `/presentations/${idPres}`, { token: tEnt, body: { accord: true } }), 403);
  check('Étudiant donne son accord', await call('PUT', `/presentations/${idPres}`, { token: tEtu, body: { accord: true } }), 200);
  const apres = check('Client : liste courte après l\'accord', await call('GET', `/public/mandat-client/${jeton}`), 200);
  const sansContact = apres.body?.presentations?.length === 1 && !JSON.stringify(apres.body).includes(etu.email);
  sansContact ? ok++ : ko++; console.log(`${sansContact ? '✅' : '❌'} Le client voit la personne, sans son email`);
  check('Client : avis invalide -> refusé', await call('PUT', `/public/mandat-client/${jeton}/presentations/${idPres}`, { body: { decision: 'peut-etre' } }), 422);
  check('Client : à rencontrer', await call('PUT', `/public/mandat-client/${jeton}/presentations/${idPres}`, { body: { decision: 'retenu', avis: 'Disponible jeudi ?' } }), 200);
  const ficheAvis = await call('GET', `/entreprise/me/mandats/${idMandatC2}`, { token: tEnt });
  const avisOk = ficheAvis.body?.presentations?.[0]?.statut === 'retenu' && ficheAvis.body?.presentations?.[0]?.avis_client === 'Disponible jeudi ?';
  avisOk ? ok++ : ko++; console.log(`${avisOk ? '✅' : '❌'} Le cabinet voit l'avis du client`);
  check('Désactiver le lien du client', await call('DELETE', `/entreprise/me/mandats/${idMandatC2}/lien-client`, { token: tEnt }), 200);
  check('Lien désactivé -> introuvable', await call('GET', `/public/mandat-client/${jeton}`), 404);
  check('Supprimer l\'offre du mandat', await call('DELETE', `/offre/${idOC3}`, { token: tEnt }), 200);
}

console.log('--- Lot C4 : tableau du cabinet, Pass Cabinet');
{
  const tab = check('Tableau de bord du cabinet', await call('GET', '/entreprise/me/cabinet/tableau', { token: tEnt }), 200);
  const tabOk = Number.isInteger(tab.body?.compteurs?.mandats_en_cours) && Array.isArray(tab.body?.echeances) && Array.isArray(tab.body?.derniers_avis)
    && tab.body?.compteurs?.a_rencontrer >= 0;
  tabOk ? ok++ : ko++; console.log(`${tabOk ? '✅' : '❌'} Tableau : compteurs, échéances et derniers avis`);
  check('Étudiant -> tableau du cabinet refusé', await call('GET', '/entreprise/me/cabinet/tableau', { token: tEtu }), 403);
  const pub = await call('GET', '/public/tarifs');
  const sansCabinet = !(pub.body?.formules ?? []).some((f) => f.formule === 'cabinet') && !(pub.body?.pass ?? []).some((p) => p.formule === 'cabinet');
  sansCabinet ? ok++ : ko++; console.log(`${sansCabinet ? '✅' : '❌'} Site public : pas de Pass Cabinet`);
}

console.log('--- Données personnelles : export et suppression du compte');
const expEtu = check('Étudiant -> télécharger ses données', await call('GET', '/compte/export', { token: tEtu }), 200);
const expOk = expEtu.body?.compte?.email === etu.email && expEtu.body?.compte?.conditions_acceptees?.version
  && Array.isArray(expEtu.body?.candidatures) && expEtu.body?.profil && !('cv' in expEtu.body.profil);
expOk ? ok++ : ko++; console.log(`${expOk ? '✅' : '❌'} Export complet (compte, conditions, profil, candidatures, sans chemin de fichier)`);
const expEnt = check('Entreprise -> télécharger ses données', await call('GET', '/compte/export', { token: tEnt }), 200);
const expEntOk = expEnt.body?.entreprise?.rccm && Array.isArray(expEnt.body?.pieces_kyc) && Array.isArray(expEnt.body?.offres);
expEntOk ? ok++ : ko++; console.log(`${expEntOk ? '✅' : '❌'} Export entreprise (informations, offres, pièces KYC)`);
check('Export sans connexion -> refusé', await call('GET', '/compte/export'), 401);
const logPro = await connecter('Connexion du professionnel (compte à supprimer)', { email: pro.email, password: pro.password });
const tPro = logPro.body.access_token;
logPro.body?.cgu_a_accepter === false ? ok++ : ko++; console.log(`${logPro.body?.cgu_a_accepter === false ? '✅' : '❌'} Conditions déjà acceptées à l'inscription`);
check('Supprimer son compte : mauvais mot de passe -> refusé', await call('DELETE', '/compte', { token: tPro, body: { password: 'faux' } }), 422);
check('Admin -> supprimer son propre compte ici -> refusé', await call('DELETE', '/compte', { token: tAdm, body: { password: ADMIN_PASSWORD } }), 422);
check('Supprimer son compte', await call('DELETE', '/compte', { token: tPro, body: { password: pro.password } }), 200);
check('Compte supprimé : connexion impossible', await call('POST', '/login', { body: { email: pro.email, password: pro.password } }), 401);

console.log('--- Nettoyage (suppression des comptes de test par l\'admin)');
const me = await call('GET', '/me', { token: tEtu });
check('Admin supprime l\'étudiant de test', await call('DELETE', `/users/${me.body.id}`, { token: tAdm }), 200);
check('Admin supprime l\'entreprise de test', await call('DELETE', `/users/${userEnt?.id}`, { token: tAdm }), 200);

console.log(`\nRésultat : ${ok} OK / ${ko} échec(s)\n`);
process.exit(ko ? 1 : 0);
