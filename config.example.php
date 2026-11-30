<?php
// Copiez ce fichier en config.php puis renseignez vos valeurs (config.php n'est jamais envoyé sur GitHub).
// Clé secrète : php -r "echo bin2hex(random_bytes(24));"

declare(strict_types=1);

const DB_HOST = '127.0.0.1';
const DB_NAME = 'le_gentleman';
const DB_USER = 'root';
const DB_PASS = '';
const DB_CHARSET = 'utf8mb4';

const BASE_URL = '/gentleman';
// Adresse publique du site, en https, une fois en ligne (ex. 'https://legentleman.sn').
// Vide = détectée automatiquement. Wave exige une adresse https pour le retour après paiement.
const SITE_URL = '';
const SHOP_NAME = 'LE GENTLEMAN';
const SHOP_TAGLINE = "L'élégance, sans compromis.";
const SHOP_ADDRESS = 'Dakar, Sénégal';
const SHOP_PHONE = '221776502698';
const WHATSAPP_NUMBER = '221776502698';
const SHOP_TIKTOK = 'https://www.tiktok.com/@legentleman395'; // page TikTok (laisser '' pour masquer)
const ORANGE_PAYMENT_LINK = '';
const FREE_DELIVERY_THRESHOLD = 100000;
// Retrait en boutique : le client peut venir chercher sa commande (gratuit), payée en ligne ou en boutique.
const SHOP_PICKUP_ENABLED = true;
const SHOP_PICKUP_ADDRESS = ''; // adresse exacte de la boutique ('' = SHOP_ADDRESS)
const SHOP_PICKUP_HOURS = '';   // ex. 'Lun–Sam, 10h–20h'

// Clé secrète du site (liens de facture). Ne pas partager, ne pas modifier une fois en ligne.
const APP_SECRET = 'A_REMPLACER_par_une_longue_cle_aleatoire';

/*
 * Paiement Wave
 * - Sans clé API : le client est envoyé sur WAVE_PAYMENT_LINK et saisit lui-même le montant.
 * - Avec clé API (portail Wave Business > Développeurs) : montant prérempli, retour automatique
 *   sur le site après paiement et confirmation automatique de la commande.
 *   WAVE_WEBHOOK_SECRET (facultatif, conseillé) : secret du webhook "checkout.session.completed"
 *   pointant vers https://votre-site/wave-webhook.php
 */
const WAVE_PAYMENT_LINK = 'https://pay.wave.com/m/M_sn_qo9ZfHWTdm-T/c/sn/';
const WAVE_API_KEY = '';
const WAVE_WEBHOOK_SECRET = '';

/*
 * Paiement en ligne 221 Pay (Wave, Orange Money) — https://221.orvlabs.com/pay
 * - Clé API : espace 221 Pay > Développeurs > Clés API (droit « payments »). Les clés sk_221_pay_test_…
 *   servent aux tests (aucun débit réel) ; passez à une clé sk_221_pay_live_… pour encaisser.
 * - Dès que la clé est renseignée, l'option « Payer en ligne » apparaît à la commande.
 * - PAY221_WEBHOOK_SECRET (conseillé) : secret whsec_… du webhook (événement payment.succeeded)
 *   pointant vers https://votre-site/pay221-webhook.php
 */
const PAY221_API_KEY = '';
const PAY221_WEBHOOK_SECRET = '';
const PAY221_API_URL = 'https://apps.orvlabs.com';
