# Jeedom Enedis — robust-sync (community fork)

Ce dépôt est un **fork communautaire non officiel** du plugin [Jeedom Enedis](https://github.com/jeedom/plugin-enedis). Les développements spécifiques présentés ici se trouvent dans la branche **`robust-sync`** du dépôt [cgail914/plugin-enedis](https://github.com/cgail914/plugin-enedis/tree/robust-sync).

> Ce projet n'est pas une publication officielle Jeedom et ne garantit pas la disponibilité des données auprès d'Enedis. Le plugin utilise toujours le service Enedis via Jeedom Cloud : un fork ne contourne ni les quotas, ni les périodes pour lesquelles Enedis n'a pas de mesures.

## Objectif

Mieux gérer les retards de publication des mesures Enedis et les trous dans l'historique Jeedom, sans supprimer les données déjà présentes.

## Principales modifications de `robust-sync`

- **Rattrapage automatique glissant sur 90 jours** : détection des journées manquantes pour les consommations journalières et les puissances maximales ; recherche des demi-heures manquantes dans la courbe de charge.
- **Courbe de charge** : priorité aux cinq jours récents, puis au maximum une requête de rattrapage supplémentaire de cinq jours par passage et par flux, lorsque la fenêtre ne chevauche pas la période récente.
- **Historique** : conservation des mesures existantes ; ajout des mesures absentes et correction des valeurs modifiées, sans supprimer les périodes que l'API ne retourne pas.
- **Cumuls mensuels et annuels** : reconstruction à partir des consommations journalières stockées lorsque le rafraîchissement automatique enregistre de nouvelles données.
- **Planification** : créneaux à **08 h, 10 h, 12 h, 14 h et 16 h** tant que des données sont à récupérer, sous réserve de quotas et de temporisations. En l'absence de données en attente, le prochain passage est planifié à 08 h le lendemain.
- **Quotas** : temporisation après les erreurs Enedis `900804` et les dépassements de quota du service Jeedom Cloud.
- **Reprise après arrêt/redémarrage** : watchdog quotidien via `cronDaily()` de Jeedom. Il détecte une tâche ponctuelle `enedis::pull` absente, désactivée ou périmée et reprogramme le lendemain à 08 h, sans appeler l'API. Les tâches futures valides (y compris les reports liés aux quotas) sont conservées.
- **Journalisation** : une absence de courbe de charge signalée par le `Not Found` spécifique d'Enedis est journalisée en `INFO` ; les historiques incomplets également. Les autres erreurs et quotas restent signalés séparément.

**Limites connues :**
- Une donnée réellement absente chez Enedis ne peut pas être reconstruite par le plugin.
- Les trous sortent du rattrapage automatique après 90 jours. La fonction **Ajout historiques** reste disponible pour des tentatives manuelles sur des périodes plus anciennes.
- La récupération manuelle des courbes de charge couvre une fenêtre de **sept jours** à partir de la date sélectionnée ; elle ne reconstitue pas automatiquement une année.
- La récupération manuelle des données journalières utilise le chemin historique de calcul des cumuls, distinct du recalcul automatique. Vérifier les cumuls après un import ancien ou partiel.
- Ce fork a été testé sur une installation Jeedom particulière ; il ne constitue pas une certification de compatibilité avec toutes les versions Jeedom et PHP.

## Installation sur un Jeedom existant (par-dessus le plugin officiel)

**Principe :** conserver le plugin Enedis **officiel** installé depuis le Market Jeedom (même équipement, commandes, autorisations et historique), puis remplacer **uniquement le fichier PHP principal** par la version de cette branche. Ce n'est ni une deuxième installation du plugin ni un second équipement Jeedom.

> Cette méthode déploie les améliorations de synchronisation situées dans `core/class/enedis.class.php`. Elle ne remplace pas l'ensemble des fichiers du fork et ne fournit donc pas forcément les changements d'interface présents sur la branche. Testée sur une installation existante ; faire une sauvegarde avant usage.

### 1. Préparer

Installer et configurer le plugin **Enedis officiel** depuis Jeedom, si ce n'est pas déjà fait. Vérifier qu'il fonctionne et que les autorisations Enedis sont actives.

Faire une **sauvegarde Jeedom**. Sauvegarder également le fichier qui sera remplacé :

```bash
sudo cp -a /var/www/html/plugins/enedis/core/class/enedis.class.php \
  /var/www/html/plugins/enedis/core/class/enedis.class.php.before-robust-sync
```

### 2. Télécharger notre version (une seule fois)

Exécuter sur le serveur Jeedom avec un utilisateur autorisé à utiliser `sudo` :

```bash
sudo mkdir -p /opt/plugin-enedis-dev
sudo chown "$(id -un):$(id -gn)" /opt/plugin-enedis-dev
git clone --branch robust-sync --single-branch \
  https://github.com/cgail914/plugin-enedis.git /opt/plugin-enedis-dev
```

Si le répertoire contient déjà un clone du dépôt, **ne pas refaire `git clone`** ; passer à l'étape suivante.

### 3. Appliquer la version améliorée

```bash
git -C /opt/plugin-enedis-dev pull --ff-only origin robust-sync
sudo cp /opt/plugin-enedis-dev/core/class/enedis.class.php \
  /var/www/html/plugins/enedis/core/class/enedis.class.php
```

Vérifier la copie :

```bash
cmp /opt/plugin-enedis-dev/core/class/enedis.class.php \
  /var/www/html/plugins/enedis/core/class/enedis.class.php && echo 'OK : identiques'
```

Il n'est normalement pas nécessaire de redémarrer Jeedom pour remplacer cette classe PHP ; contrôler le journal lors de la prochaine exécution planifiée.

### 4. Mettre à jour ultérieurement

Le dépôt local est conservé dans `/opt`, contrairement à `/tmp` qui peut être nettoyé au redémarrage. Les deux commandes à retenir :

```bash
git -C /opt/plugin-enedis-dev pull --ff-only origin robust-sync
sudo cp /opt/plugin-enedis-dev/core/class/enedis.class.php /var/www/html/plugins/enedis/core/class/
```

Ces commandes **ne déploient que la classe PHP**. Si une future version exige d'autres fichiers, consulter les notes du changement avant de déployer.

### Retour arrière

Pour restaurer le fichier du plugin officiel sauvegardé à l'étape 1 :

```bash
sudo cp /var/www/html/plugins/enedis/core/class/enedis.class.php.before-robust-sync \
  /var/www/html/plugins/enedis/core/class/enedis.class.php
```

Puis vérifier les logs et le fonctionnement de Jeedom. Une réinstallation des fichiers officiels depuis le Market est également possible, mais nécessite de tenir compte des versions et de la sauvegarde Jeedom.

**Attention :** une mise à jour du plugin via le Market peut écraser le fichier personnalisé. Il faudra alors vérifier la compatibilité avec la nouvelle version officielle **avant** de recopier l'ancienne classe du fork. Ne pas recopier automatiquement la classe si la version amont a changé.

> **Déploiement** : le watchdog est dans `core/class/enedis.class.php`, donc la copie de ce fichier suffit. La vérification est exécutée automatiquement par le cron quotidien des plugins Jeedom ; aucune tâche Linux séparée n'est nécessaire. Les traces temporaires `API DIAG` ont été retirées après le diagnostic de décembre 2026.

## Vérification

Consulter le journal `enedis` dans Jeedom. Exemples de messages attendus :

```text
Load curve RECENT consumption: ...
Load curve BACKFILL consumption: ...
Load curve BACKFILL skipped (overlaps RECENT): ...
Aucune donnée disponible pour courbe_de_charge_consommation : ...
Prochaine programmation : ...
```

Pour les données journalières, les courbes horaires et les puissances maximales, l'API peut retourner moins de mesures que demandé. Ce n'est pas nécessairement une erreur de communication. Une réponse vide ou incomplète n'implique pas que la mesure existe chez Enedis.

## Développement et contributions

Les modifications sont destinées à être examinées, adaptées et éventuellement proposées au projet amont. Les contributions et signalements de problèmes doivent inclure la version Jeedom, les symptômes, les plages de dates et des journaux expurgés de tout PDL, identifiant ou secret.

Tests de logique disponibles dans `tests/logic_smoke.php` (environnement de simulation, sans connexion à Jeedom). Les tests ne remplacent pas une validation sur un Jeedom réel.

## Licence et attribution

Projet dérivé du plugin Jeedom Enedis ; les droits, crédits et dispositions de licence du projet d'origine restent applicables. Voir les en-têtes des fichiers sources et `plugin_info/info.json` (licence indiquée : AGPL).
