// Crée une candidature de démo (étudiant démo -> offre "Stage développeur Laravel"). Usage : node scripts/demo-candidature.mjs .env
import { readFileSync } from 'node:fs';
const env = Object.fromEntries(readFileSync(process.argv[2], 'utf8').split(/\r?\n/).filter(l => /^[A-Z_]+=/.test(l)).map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const API = 'http://127.0.0.1:8000/api';
const login = await (await fetch(API + '/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  body: JSON.stringify({ email: 'demo.etudiant@devstage.gn', password: env.DEMO_PASSWORD }) })).json();
const offres = await (await fetch(API + '/offre')).json();
const offre = offres.find(o => o.titre === 'Stage développeur Laravel');
const fd = new FormData();
fd.append('offre_id', String(offre.id));
fd.append('lettre_motivation', "Madame, Monsieur,\n\nÉtudiant en Licence 3 de génie informatique à l'IST Mamou, je souhaite rejoindre Kaloum Digital pour ce stage Laravel.\nJ'ai déjà réalisé une API REST de gestion de stages en Laravel 12.\n\nCordialement,\nMamadou Bah");
fd.append('cv', new Blob(['%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF'], { type: 'application/pdf' }), 'CV-Mamadou-Bah.pdf');
const r = await fetch(API + '/postuler', { method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + login.access_token }, body: fd });
console.log(r.status, (await r.text()).slice(0, 90));
