# LE GENTLEMAN

Boutique en ligne de mode masculine (PHP + MySQL + Tailwind CSS) : catalogue, panier, commande WhatsApp, paiement Wave / Orange Money, coffrets cadeaux, thèmes de fête et administration.

## Installation

1. Copier le projet dans le dossier web (ex. `C:\wamp64\www\gentleman`).
2. **Nouvelle installation** : importer uniquement `sql/schema.sql` (il crée la base `le_gentleman` et contient déjà
   toutes les migrations). Les fichiers `sql/migration-*.sql`, `analytics.sql`, `qr-campaigns.sql` et `gift-boxes.sql`
   servent seulement à mettre à jour une base **déjà existante** : sur une base neuve, ils échouent (colonnes en double).
3. Copier `config.example.php` en `config.php` et renseigner :
   - les accès à la base de données ;
   - `APP_SECRET` : une longue clé aléatoire (`php -r "echo bin2hex(random_bytes(24));"`) ;
   - `BASE_URL` (`/gentleman` en local, `''` si le site est à la racine du domaine) ;
   - les paramètres WhatsApp et Wave.
4. Styles : `npm install` puis `npm run build:css` (après toute modification de classes Tailwind).
5. Rendre `assets/uploads/` accessible en écriture (photos ajoutées depuis l'admin).

Les chemins d'images enregistrés en base (ex. `/gentleman/assets/uploads/…` venant de l'installation locale)
sont recalculés automatiquement avec le `BASE_URL` du serveur : aucune modification de la base n'est nécessaire.

## Administration

`/admin/` : produits, stocks, commandes, clients, coffrets, promotions, thèmes de fête, livraisons, statistiques, QR codes.

⚠️ Le compte créé par `sql/schema.sql` (`admin@legentleman.sn`) a un mot de passe par défaut : changez-le immédiatement
(`php sql/reset-admin.php` ou Admin → Paramètres).

## Catalogue Meta / WhatsApp Business

Après déploiement, le flux public au format CSV sera disponible à l'adresse `https://legentleman.shop/meta-products.php`.
Il est généré à la demande à partir des produits actifs et de leurs stocks ; chaque combinaison taille/couleur est publiée comme
variante. Les articles sans image locale valide ou URL HTTPS d'image sont ignorés, et les variantes sans stock sont
transmises comme `out of stock`. Aucune donnée client ou d'administration n'est incluse.

Dans Commerce Manager, créez ou sélectionnez un catalogue, puis ajoutez une source de données par flux et saisissez
cette URL. Configurez une récupération programmée (horaire si Meta la propose, sinon quotidienne), lancez une
récupération de test et vérifiez les erreurs et les articles importés. Les changements de stock sont donc appliqués
à la prochaine récupération. Ensuite, dans les paramètres de l'entreprise, associez ce catalogue au compte WhatsApp
Business concerné et vérifiez son affichage dans WhatsApp Business.
