# Maintenance CI des checkpoints

## Etat de livraison

Implementation preparatoire. Les 27 scenarios locaux de reconciliation ont
reussi sous PowerShell 7.6.6. Apres correction de -NoEnumerate, les 15 controles
PostgreSQL simules ont reussi. Aucune execution reelle Linux/Docker/PostgreSQL
n'a ete effectuee; aucune compatibilite CI reelle n'est certifiee. Le registre contient
desormais `approval.status: approved` et `historical_authenticity: operator-attested`.
L'approbation retrospective est enregistree; le job integrity reste tenu de
verifier sa validite avant installation de dependances applicatives ou demarrage
des jobs PostgreSQL. Aucun resultat de
test, compatibilite Linux ou certification historique n'est presume.

## Provenance retrospective et approbation

Les quatre manifestes proviennent des fichiers locaux non versionnes, pas des
arbres Git historiques. Le base64 conserve leurs octets exacts, y compris les
fins de ligne. SHA-256 protege l'integrite APRES approbation; il ne prouve pas
leur existence ni leur contenu avant les commits. Les empreintes des journaux
locaux du registre sont des corroborations, sans preuve independante.

L'approbation retrospective enregistree porte sur les quatre archives et leurs
associations checkpoint/SHA Git/tailles/empreintes. La declaration humaine
consigne les reserves: elle ne prouve ni le contenu au moment des commits,
ni les autorisations humaines passees, ni les conditions exactes des validations.
Elle ne certifie pas la reussite des essais Linux/PostgreSQL. Les fichiers
historiques ne doivent jamais etre reformates, corriges ou stages.

L'objet d'approbation exclusivement humaine est desormais renseigne selon ce schema:

```json
{
  "status": "approved",
  "operator": "identite reelle de l'operateur",
  "approved_at": "date ISO-8601 reelle avec fuseau",
  "reference": "reference durable de la decision humaine",
  "statement": "declaration reelle de reconciliation retrospective et reserves"
}
```

`historical_authenticity` est desormais `operator-attested`. Aucun outil
ne remplit ces champs. Les octets/empreintes des quatre archives restent fixes;
le validateur les compare aussi a quatre specifications fermees dans le code.
Une cinquieme entree, un autre SHA, un doublon ou une archive alteree bloque.

## Six chemins autorises

- `.github/workflows/checkpoint-validate.yml`
- `checkpoints/reconciliation/2.6.26-2.6.29.json`
- `checkpoints/ci/Validate-CheckpointHistory.ps1`
- `checkpoints/ci/Initialize-DisposablePostgres.ps1`
- `checkpoints/tests/Run-CiReconciliationTests.ps1`
- `checkpoints/ci/README.md`

Aucun changement de state.json, hooks, helpers locaux, code metier, fichiers
lock, manifestes historiques ou tags. Le format de maintenance
`fix(checkpoint): ...` est deja reconnu par les hooks; il ne dispense jamais
de l'autorisation humaine pour le commit. Aucun nouveau checkpoint metier.

## Environnement a approuver avant activation

Runner GitHub heberge `ubuntu-24.04`, PHP exactement `8.5.8` (version des logs
historiques). Sur Linux, `Install-Php858-Linux.sh` verifie le SHA-256 de l'archive
officielle avant de compiler dans `RUNNER_TEMP`, puis verifie le PHP construit,
les extensions et Composer 2.10.2. Les processus dans le namespace PostgreSQL
utilisent ce meme binaire absolu. Le job Windows conserve setup-php et sa demande
PHP 8.5.8 ; les scripts de tests locaux n'imposent pas eux-memes cette version.
Actions checkout 4.2.2, setup-php 2.35.5 sur Windows, upload-artifact 4.6.2
et download-artifact 4.1.8 references par SHA. Pas de dependance frontend.

Variables de depot a choisir et configurer par l'operateur:

| Variable | Contrat |
| --- | --- |
| CHECKPOINT_PWSH_VERSION | `7.6.6` utilise localement; approbation et egalite avec le runner requises |
| CHECKPOINT_COMPOSER_VERSION | `2.10.2`, fixe dans le workflow |
| CHECKPOINT_POSTGRES_IMAGE | Image officielle `postgres:16.N[-distro]@sha256:64hex` ou `17.N[-distro]`, version mineure et digest reels a approuver |

Aucun numero ou digest non approuve n'est invente. Une variable absente,
version differente ou extension manquante bloque. Le runner heberge peut
evoluer: son ImageVersion et les versions effectives entrent dans la cle de
certification. Composer installe chaque composer.lock historique et execute
ses scripts dans une archive temporaire; check-platform-reqs est obligatoire.
Pas de composer update, ignore-platform-reqs, artisan migrate global, .env
local ou secret de production. Les scripts applicatifs ne recoivent pas GH_TOKEN.

Les scripts Windows existants ne sont pas importes sur Linux: Common.ps1
convertit les chemins en backslashes et les hooks invoquent powershell.exe.
Les nouveaux scripts exigent PowerShell 7 / .NET (JsonDocument, ArgumentList,
Convert.ToHexString). Les tests existants Run-SystemTests.ps1 sont planifies
dans un job bloquant windows-2022, sous Windows PowerShell 5.1, apres le gate
d'approbation; ils ne sont pas declares compatibles Linux. Le nouveau runner de controles utilise des depots Git
temporaires, sans application, reseau ou DB.

## Selection et securite obligatoires

Les bornes proviennent du JSON GITHUB_EVENT_PATH: before/after pour push,
base.sha/head.sha pour PR, jamais le SHA de merge synthetique de la PR.
Creation de branche: historique complet, racine incluse. Suppression: resultat
explicitement vide. SHA invalide/objet absent/commande Git en echec bloque.

Chaque commit checkpoint de la plage doit avoir son manifeste dans son propre
arbre, sauf les quatre exceptions approuvees. Les quatre exceptions presentes
dans l'ascendance sont controlees a chaque evenement, meme hors de la plage.
Allowlist appliquee au diff complet sans baseline_dirty_paths, diff --check,
scan des conflits sur tout l'arbre. Les commits checkpoint de merge sont
refuses faute de politique de diff approuvee. Les tags historiques sont lus,
jamais crees ou deplaces. Un manifeste peut etre 100644 uniquement.

La commande officielle des quatre etapes est adaptee en arguments natifs:
PHP, memory_limit=512M, PHPUnit, do-not-cache-result, filtre de classes exact.
Les suites ne sont pas retirees. fail-on-skipped, fail-on-empty-test-suite et
JUnit sont ajoutes. Toute classe du filtre doit produire des tests. Aucun
resultat zero, skip, failure ou error ne peut etre valide. Une commande future
hors de cette grammaire bloque: elle necessite un adaptateur revu, jamais un
Invoke-Expression arbitraire ni un skip implicite.

Le bilan validate-checkpoints utilise always(), exige integrity/control_tests/local_system
reussis, les jobs de tests planifies reussis et une couverture exacte des SHA
dans les rapports. Un job annule, absent ou ignore quand requis est fatal.
Proteger cette verification dans les regles de branche. Les changements du
workflow, des scripts et de l'approbation doivent recevoir une revue humaine;
un workflow editable ne constitue pas une protection contre son propre auteur.

## Reutilisation d'une certification historique

Sans preuve recevable, les quatre commandes historiques sont rejouees sur leurs
SHA originaux. Maximum deux jobs de tests simultanes; les nouveaux checkpoints
sont ensuite testes separement, toujours bloquants et jamais couverts par la
preuve historique.

Le seul justificatif de reutilisation est un artefact checkpoint-certification
d'une execution GitHub reussie de ce meme workflow, evenement push du meme
depot sur la branche protegee avant-claude, commit ancetre de la tete courante,
age maximum 30 jours depuis le rejeu complet initial (non renouvele par une
reutilisation), run_id/run_attempt verifies et digest SHA-256 de l'archive
compare aux metadonnees GitHub. Une preuve de PR, de fork,
de branche non protegee, expiree, inaccessible, trop grande ou au contenu
incoherent est refusee; le rejeu complet remplace alors la reutilisation.

La cle contient tous les blobs/modes/chemins de l'arbre courant sauf README.md,
checkpoints/ci/README.md et docs/*.md, ainsi que PHP, Composer, pwsh, extensions,
libpq, Git, digest PostgreSQL et ImageVersion. Ainsi code, tests, migrations,
configuration, lock, registre ou outils modifies invalident la preuve. Les
rapports d'execution doivent retrouver le meme profil que le plan. Un cache
de dependances n'est jamais une preuve. La selection est affichee dans le
resume GitHub et le plan versionne comme artefact de l'execution.

## PostgreSQL reel jetable

Chaque job dispose de son propre conteneur officiel fige par digest, PGDATA en
tmpfs, labels de run, port 5432, compte admin uniquement dans ce service.
Le helper refuse runner auto-heberge, autre image/label/port, donnees montees
sur stockage persistant, identite ou vacuite incorrecte. Les roles de tests
n'ont ni superuser, ni creation DB/role. CONNECT PUBLIC est retire.

| Etape | Base | Role | Variables |
| --- | --- | --- | --- |
| 2.6.26 | magarrou_2626_disposable_ci | checkpoint_2626 | D2_6_26_PG_* |
| 2.6.27 | magarrou_2627_disposable_ci | checkpoint_2627 | D2_6_27_PG_* |
| 2.6.28 | magarrou_2628_disposable_ci | checkpoint_2628 | D2_6_28_PG_* |
| 2.6.29 | magarrou_2629_disposable_ci | checkpoint_2629 | D2_6_29_PG_* |

Les mots de passe aleatoires sont masques avant export GITHUB_ENV. Une base
existante n'est ni nettoyee ni reutilisee: CREATE echoue. Le helper ne fait
aucune migration, aucun DROP/RENAME DATABASE et aucune lecture de .env.

Les deux services exigent POSTGRES_INITDB_ARGS avec --auth-host=scram-sha-256
et --auth-local=scram-sha-256. Le bootstrap psql authentifie aussi le socket Unix.
Le helper refuse toute regle pg_hba_file_rules non SCRAM ou invalide, verifie
password_encryption et les verificateurs SCRAM des cinq roles. Le mot de passe
admin initial du service est seulement un bootstrap: il est remplace par 32
octets aleatoires avant Composer/PHPUnit, masque et jamais exporte vers les tests.
CONNECT PUBLIC est aussi retire de postgres, template1 et checkpoint_admin.
Seul 127.0.0.1:5432 est publie; toute autre adresse dans docker inspect bloque.
PostgreSQL 18 et les versions flottantes sont refuses. Aucun digest n'est fourni
sans verification de provenance et decision humaine.

A chaque verification avant/apres PHPUnit, 20 refus sont obligatoires: quatre
mauvais mots de passe, quatre identites de role incorrectes et douze acces
inter-bases avec les identifiants valides du role demandeur. Une connexion
reussie inattendue ou un autre diagnostic bloque. PDO/libpq rapporte 08006 pour
ces echecs de connexion: le helper exige aussi le diagnostic serveur precis.
lc_messages est fixe a C uniquement dans ce conteneur jetable, via ALTER SYSTEM
et rechargement; sa valeur est verifiee avant les refus. Des connexions positives
fraiches avant/apres les refus empechent de compter une indisponibilite comme
un succes. Aucun de ces controles PostgreSQL n'a ete execute reellement localement;
les 15 controles simules reussis ne constituent pas une verification PostgreSQL reelle.

IMPORTANT: une connexion via port Docker publie donnerait normalement une
adresse de bridge dans inet_server_addr(), interdite par les tests immuables.
Les verifications PDO et PHPUnit entrent donc UNIQUEMENT dans l'espace reseau
du conteneur verifie avec sudo nsenter --net. PHP et les fichiers restent ceux
du runner. Client/serveur utilisent reellement 127.0.0.1:5432. Identite, verrous
advisory, transactions et gardes historiques restent inchanges. Ce mecanisme
Linux doit etre prouve par les tests futurs; une impossibilite bloque, sans
remplacement d'adresse ni affaiblissement de garde. Composer reste hors de cet
espace reseau. Les quatre bases sont verifiees vides apres chaque commande.

sudo -n entre dans le namespace, puis nsenter --setgid/--setuid reprend les
identifiants non nuls du runner et retire les groupes supplementaires. PHP de
verification controle ses quatre UID/GID Linux dans /proc/self/status;
PHPUnit utilise le meme abaissement de privileges, sans --keep-caps. Un outil
absent, un runner root ou une entree de namespace impossible bloque.
Ce dispositif ne constitue pas une sandbox applicative: le runner possede
sudo et Docker. Les dependances et le code execute doivent etre revus.

## Manifestes futurs

L'operateur approuve et deverrouille le manifeste, puis autorise son
versionnement dans un commit de metadonnees AVANT le commit metier. Le manifeste
n'est pas ajoute a l'allowlist metier. validate -> authorize interactif -> commit
reste le parcours local. Un cinquieme checkpoint sans manifeste versionne
echoue, sans nouvelle exception. state.json reste un etat local, pas une
attestation CI.

## Verification future et criteres d'acceptation

Ne rien executer sans autorisation correspondante. Les controles prepares
couvrent pending/incomplete approval, hashes/octets/tailles, doublons/entrees
inconnues, bornes push/PR/creation/suppression/divergence, objet absent,
manifeste futur pre-versionne, fichier hors allowlist, resultats manquants,
dupliques, ignores/vides ou cle obsolete.

Avant validation de la maintenance, effectuer aussi des essais GitHub autorises
pour preuve indisponible/expiree/PR/profil divergent, premiere certification,
reutilisation documentaire, invalidation par code/outil/environnement,
configuration PG absente/mauvaise/non vide, identite 127.0.0.1 sous nsenter,
isolation des roles, quatre commandes historiques sans skip, panne/annulation
de job et checkpoint inconnu. Les tests de hooks existants restent a executer
sur Windows en depot temporaire. Aucun de ces essais n'est annonce reussi.

Temps indicatifs des logs Windows historiques: 2m25, 4m38, 5m43, 7m50.
Premiere reconciliation Linux avec deux jobs: estimer 15-25 min; controles avec
preuve reutilisable 1-3 min; nouveau checkpoint comparable a 2.6.29 10-15 min.
Les telechargements et runners variables peuvent augmenter ces durees.

## Points bloquants actuels

1. Approbation retrospective enregistree; elle n'autorise pas a elle seule les executions CI.
2. PowerShell exact et version/digest PostgreSQL doivent etre configures ; Composer est fixe a 2.10.2.
3. Controles locaux reussis: 27 scenarios de reconciliation sous PowerShell 7.6.6
   et 15 controles PostgreSQL simules apres correction de -NoEnumerate. Aucune
   execution reelle Linux/Docker/PostgreSQL ni certification de compatibilite CI reelle.
4. Aucune certification historique de confiance disponible.
5. Protection de branche/check requis et revue humaine a verifier par operateur.
6. Ancien checkpoint hors des quatre archives sans manifeste, s'il entre dans
   une plage: echec volontaire; aucune reconciliation supplementaire automatique.
7. Les tags historiques controles doivent etre disponibles dans le checkout
   CI. Leur presence sur le serveur n'est pas connue sans lecture distante;
   cette maintenance ne publie aucun tag et ne compense pas un tag absent.

## Preconditions du premier essai CI

La reconciliation retrospective est deja approuvee. L'operateur doit encore
approuver separement les versions et digest, le commit de maintenance et sa
publication. Verifier la compilation PHP 8.5.8 sur Linux et sa disponibilite
via l'action Windows, Composer 2.10.2, PowerShell 7.6.6 exact et les extensions/locks historiques.
Choisir une image officielle 16.N ou 17.N precise, verifier son digest publie et
son architecture; renseigner les variables uniquement apres approbation.
Verifier les quatre tags distants et SHA originaux, la protection de branche
et le check obligatoire validate-checkpoints. Ne publier/recreer aucun tag
sans autorisation distincte. Aucun workflow_dispatch n'est actuellement prevu.

Definir la plage avant publication: un push de creation (before nul) parcourt
tout l'historique et peut refuser des checkpoints plus anciens non reconcilies.
Une PR bornee vers avant-claude ne supprime pas le workflow push de creation.
Un objet Git manquant ou un checkpoint inconnu doit rester bloquant.
Le premier essai autorise doit prouver nsenter/non-root, SCRAM TCP et socket,
les 20 refus avant/apres chaque contrat, les quatre commandes sans skip,
vacuite finale et couverture exacte des resultats. Toute erreur reste rouge;
aucun repli sans PostgreSQL ou adaptation des manifestes n'est permis.
