<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= esc($title ?? 'Sign In') ?> - SYNAPSE Campus Health & Guidance</title>
  <meta name="robots" content="noindex, nofollow">
  <meta name="csrf-name" content="<?= csrf_token() ?>">
  <meta name="csrf-token" content="<?= csrf_hash() ?>">
  <meta name="csrf-header" content="<?= csrf_header() ?>">

  <!-- Favicons -->
  <link rel="icon" type="image/x-icon" href="<?= base_url('favicon.ico') ?>">
  <link rel="icon" type="image/png" sizes="192x192" href="<?= base_url('favicon-192.png') ?>">
  <link rel="apple-touch-icon" sizes="180x180" href="<?= base_url('favicon-180.png') ?>">

  <!-- Pre-paint theme restoration to preserve dark mode after logout -->
  <script src="<?= base_url('assets/js/auth-theme-init.js') ?>"></script>

  <!-- Local Fonts - Nunito Sans + Poppins -->
  <link href="<?= base_url('assets/css/core/fonts.css') ?>" rel="stylesheet">

  <!-- Vendor CSS Files -->
  <link href="<?= base_url('assets/vendor/bootstrap/css/bootstrap.min.css') ?>" rel="stylesheet">
  <link href="<?= base_url('assets/vendor/bootstrap-icons/bootstrap-icons.css') ?>" rel="stylesheet">

  <!-- NiceAdmin Master CSS File (Native Typography, Spacing, and Components) -->
  <link href="<?= base_url('assets/css/style.css') ?>" rel="stylesheet">

  <!-- Split Layout & Social Dock Geometry -->
  <style>
    :root {
      --fu-maroon: #800000;
      --fu-maroon-hover: #6b0000;
      --fu-maroon-active: #5a0000;
    }

    body {
      margin: 0;
      padding: 0;
      min-height: 100vh;
      min-height: 100dvh;
      background-color: #ffffff;
      color: #1a1a1a;
      transition: none !important;
    }

    .auth-main-wrapper,
    .auth-main-wrapper > .row,
    .auth-photo-aside,
    .auth-pane {
      min-height: 100vh;
      min-height: 100dvh;
    }

    .auth-pane {
      --auth-logo-height: 56px;
      padding: 1.5rem;
    }

    .auth-form-container, .auth-socials { max-width: 380px; min-width: 0; }
    .auth-form-container, .auth-socials { flex-shrink: 0; }
    .auth-brand { margin-bottom: 1.5rem; }
    .auth-brand-mark { min-height: var(--auth-logo-height); margin-bottom: 1rem; }
    .auth-brand-mark img { max-width: 100%; }
    .auth-brand-logo { height: var(--auth-logo-height); width: auto; object-fit: contain; }
    .auth-portal-badge { letter-spacing: 0.05rem; font-size: 0.72rem; }
    .auth-signin-form { margin-top: 1.5rem; }
    .auth-field-group { margin-bottom: 0.95rem; }
    .auth-password-group { margin-bottom: 1.35rem; }
    .auth-field-label {
      display: block;
      margin-bottom: 0.36rem;
      font-size: 0.8125rem;
      font-weight: 600;
      color: #1f2937;
    }
    [data-theme="dark"] .auth-field-label {
      color: #e5e7eb;
    }
    .auth-help { margin-top: 1.25rem; font-size: 0.8rem; }
    .auth-privacy-bar {
      margin-top: 0.5rem;
      display: flex;
      justify-content: center;
    }
    .auth-privacy-trigger {
      display: inline-flex;
      align-items: center;
      gap: 0.35rem;
      padding: 0.22rem 0.6rem;
      min-height: 0;
      height: auto;
      line-height: 1.25;
      border: 1px solid transparent;
      border-radius: 6px;
      background-color: var(--fu-maroon, #800000);
      cursor: pointer;
      font-size: 0.78rem;
      font-weight: 600;
      color: #ffffff;
      text-decoration: none;
      transition: background-color 0.14s ease, border-color 0.14s ease, color 0.14s ease;
    }
    .auth-privacy-trigger:hover,
    .auth-privacy-trigger:focus-visible {
      background-color: var(--fu-maroon-hover, #6b0000);
      border-color: transparent;
      color: #ffffff;
      text-decoration: none;
    }
    .auth-privacy-trigger:active {
      background-color: var(--fu-maroon-active, #5a0000);
      color: #ffffff;
    }
    .auth-privacy-trigger:focus-visible {
      outline: 2px solid var(--fu-maroon, #800000);
      outline-offset: 2px;
    }
    [data-theme="dark"] .auth-privacy-trigger {
      background-color: #8f1616;
      border-color: rgba(255, 255, 255, 0.1);
      color: #ffffff;
    }
    [data-theme="dark"] .auth-privacy-trigger:hover,
    [data-theme="dark"] .auth-privacy-trigger:focus-visible {
      background-color: #a31b1b;
      border-color: rgba(255, 255, 255, 0.16);
      color: #ffffff;
    }
    [data-theme="dark"] .auth-privacy-trigger:active {
      background-color: #7a1212;
      color: #ffffff;
    }
    [data-theme="dark"] .auth-privacy-trigger:focus-visible {
      outline-color: #f0a8a8;
    }

    /* Standalone Privacy Policy page & Login Modal */
    .auth-policy-shell {
      min-height: 100vh;
      min-height: 100dvh;
      padding: 2rem 1rem 3rem;
      display: flex;
      justify-content: center;
      align-items: flex-start;
      background-color: #f8f9fb;
    }
    [data-theme="dark"] .auth-policy-shell {
      background-color: #121212;
    }
    .auth-policy-card {
      width: 100%;
      max-width: 820px;
      background-color: #ffffff;
      border: 1px solid #e5e7eb;
      border-radius: 14px;
      box-shadow: 0 4px 20px rgba(15, 23, 42, 0.06);
      overflow: hidden;
    }
    [data-theme="dark"] .auth-policy-card {
      background-color: #1a1a1a;
      border-color: rgba(255, 255, 255, 0.12);
      color: #e5e7eb;
    }
    .auth-policy-header {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 1rem;
      padding: 1.25rem 1.75rem;
      border-bottom: 1px solid #e5e7eb;
      background-color: #fcfcfd;
    }
    [data-theme="dark"] .auth-policy-header {
      background-color: #202020;
      border-bottom-color: rgba(255, 255, 255, 0.1);
    }
    .auth-policy-brand {
      display: flex;
      align-items: center;
      gap: 0.9rem;
    }
    .auth-policy-logo {
      height: 40px;
      width: auto;
      object-fit: contain;
    }
    .auth-policy-eyebrow {
      margin: 0;
      font-size: 0.7rem;
      font-weight: 700;
      letter-spacing: 0.08em;
      color: var(--fu-maroon, #800000);
    }
    [data-theme="dark"] .auth-policy-eyebrow {
      color: #f0a8a8;
    }
    .auth-policy-title {
      margin: 0;
      font-size: 1.25rem;
      font-weight: 700;
      color: #111827;
    }
    [data-theme="dark"] .auth-policy-title {
      color: #f9fafb;
    }
    .auth-policy-body {
      padding: 1.75rem;
    }

    .fu-privacy-policy {
      font-size: 0.9rem;
      line-height: 1.65;
      color: #1f2937;
    }
    [data-theme="dark"] .fu-privacy-policy {
      color: #e5e7eb;
    }
    .fu-pp-section + .fu-pp-section {
      margin-top: 1.4rem;
      padding-top: 1.15rem;
      border-top: 1px solid #eef0f4;
    }
    [data-theme="dark"] .fu-pp-section + .fu-pp-section {
      border-top-color: rgba(255, 255, 255, 0.08);
    }
    .fu-pp-heading {
      font-size: 0.95rem;
      font-weight: 700;
      color: var(--fu-maroon, #800000);
      letter-spacing: 0.02em;
      margin-bottom: 0.65rem;
    }
    [data-theme="dark"] .fu-pp-heading {
      color: #f0a8a8;
    }
    .fu-pp-subheading {
      font-size: 0.875rem;
      font-weight: 700;
      color: #111827;
      margin-top: 0.9rem;
      margin-bottom: 0.45rem;
    }
    [data-theme="dark"] .fu-pp-subheading {
      color: #f3f4f6;
    }
    .fu-privacy-policy p {
      margin-bottom: 0.65rem;
    }
    .fu-privacy-policy p:last-child {
      margin-bottom: 0;
    }
    .fu-pp-list,
    .fu-pp-alpha-list {
      margin-bottom: 0.65rem;
      padding-left: 1.35rem;
    }
    .fu-pp-alpha-list {
      list-style: none;
      padding-left: 0.5rem;
    }
    .fu-pp-list li,
    .fu-pp-alpha-list li {
      margin-bottom: 0.35rem;
    }
    .fu-pp-sublist {
      margin-top: 0.35rem;
      padding-left: 1.25rem;
    }

    .auth-privacy-modal .modal-content {
      border-radius: var(--radius-lg, 0.25rem);
      box-shadow: none;
    }
    .auth-privacy-modal .modal-header .bi {
      color: var(--fu-maroon, #800000);
    }
    .auth-privacy-close-btn {
      background-color: var(--fu-maroon, #800000);
      border-color: var(--fu-maroon, #800000);
    }
    .auth-privacy-close-btn:hover {
      background-color: var(--fu-maroon-hover, #6b0000);
      border-color: var(--fu-maroon-hover, #6b0000);
    }
    :is([data-theme="dark"], body.dark-mode) .auth-privacy-modal .modal-content {
      background-color: #1a1a1a;
      color: #f0f0f0;
      border-color: rgba(255, 255, 255, 0.14);
    }
    :is([data-theme="dark"], body.dark-mode) .auth-privacy-modal .modal-header,
    :is([data-theme="dark"], body.dark-mode) .auth-privacy-modal .modal-footer {
      border-color: rgba(255, 255, 255, 0.1);
    }
    :is([data-theme="dark"], body.dark-mode) .auth-privacy-modal .modal-header .bi {
      color: #f0a8a8;
    }
    :is([data-theme="dark"], body.dark-mode) .auth-privacy-modal .btn-close {
      filter: invert(1) grayscale(100%) brightness(200%);
    }
    #auth-alerts:focus { outline: none; }
    #auth-alerts:focus-visible { outline: 2px solid var(--fu-maroon); outline-offset: 2px; border-radius: 0.375rem; }
    .auth-socials { margin-top: 1.25rem; padding-top: 0; padding-bottom: 0; }
    .auth-socials-heading { margin-bottom: .35rem; }
    .auth-socials-divider { height: 1px; }
    .auth-socials-title { font-size: 0.65rem; letter-spacing: 0.05rem; }

    @media (min-width: 576px) {
      .auth-pane { padding: 3rem; }
    }

    /* Compact decoration and whitespace on short screens, never the controls.
       Content remains in normal flow so errors and enlarged text can scroll. */
    @media (max-height: 760px) {
      .auth-pane { --auth-logo-height: 44px; padding-top: 1rem; padding-bottom: 1rem; }
      .auth-brand { margin-bottom: 1rem; }
      .auth-brand-mark { margin-bottom: .5rem; }
      .auth-signin-form { margin-top: 1rem; }
      .auth-password-group { margin-bottom: 1rem; }
      .auth-socials { margin-top: .875rem; }
      .auth-socials-heading { margin-bottom: .25rem; }
      .auth-socials .social-seal { width: 36px; height: 36px; }
      .auth-socials .social-item { padding-top: .375rem; padding-bottom: .375rem; }
      .auth-help { margin-top: .875rem; }
      .auth-privacy-bar { margin-top: .35rem; }
    }

    @media (max-height: 640px) {
      .auth-pane { --auth-logo-height: 40px; }
      .auth-brand, .auth-password-group { margin-bottom: .75rem; }
      .auth-field-group { margin-bottom: .65rem; }
      .auth-signin-form { margin-top: .75rem; }
      .auth-signin-form .auth-input,
      .auth-signin-form .auth-submit-btn {
        height: 38px;
        min-height: 38px;
      }
      .auth-socials { margin-top: .625rem; }
      .auth-socials .social-seal { width: 32px; height: 32px; }
      .auth-help { margin-top: .625rem; }
      .auth-privacy-bar { margin-top: .25rem; }
    }

    .auth-pane .alert {
      font-size: 0.8125rem;
      line-height: 1.45;
      padding: 0.72rem 2.5rem 0.72rem 0.9rem;
    }

    .auth-pane .alert.synapse-flash-alert {
      align-items: flex-start;
    }

    .auth-pane .alert.synapse-flash-alert .synapse-flash-icon {
      margin-top: 0.14rem;
    }

    .auth-pane .alert.alert-dismissible .btn-close {
      top: 0.58rem;
      right: 0.6rem;
      transform: none;
      width: 1.5rem;
      height: 1.5rem;
      padding: 0;
      background-size: 0.65rem;
      filter: none;
      opacity: 0.55;
    }

    :is(html[data-theme="dark"], html:not([data-theme="light"]) body.dark-mode) .auth-pane .alert.alert-dismissible .btn-close {
      filter: invert(1) grayscale(100%) brightness(200%);
    }

    .auth-pane .alert-dismissible .btn-close:hover,
    .auth-pane .alert-dismissible .btn-close:focus-visible {
      opacity: 1;
    }

    /* Theme-aware logo/image visibility toggles */
    .synapse-logo-light {
      display: block !important;
    }
    .synapse-logo-dark {
      display: none !important;
    }

    [data-theme="dark"] .synapse-logo-light {
      display: none !important;
    }
    [data-theme="dark"] .synapse-logo-dark {
      display: block !important;
    }

    /* Zero-lag instant background transition on login screen */
    .auth-main-wrapper,
    .auth-photo-aside,
    .auth-pane {
      transition: none !important;
    }

    [data-theme="dark"] body,
    [data-theme="dark"] .auth-main-wrapper,
    [data-theme="dark"] .auth-photo-aside {
      background-color: #121212 !important;
      color: #f0f0f0 !important;
    }

    .auth-photo-aside {
      position: relative;
    }

    .auth-photo-container {
      position: absolute;
      inset: 0;
      border-radius: 0;
      background-color: var(--surface-color, #ffffff);
      border: 0 !important;
      outline: 0 !important;
      box-shadow: none !important;
    }

    /* Keep Bootstrap's fade opacity/stacking: the outgoing image remains opaque
       underneath the incoming image until the latter has finished fading in. */
    #loginPhotoCarousel.carousel-fade .carousel-item {
      transition: opacity 0.9s ease-in-out;
    }

    /* Bootstrap completes slides on a timer as well as transitionend. Snap the
       newly active slide fully opaque so a fractional final frame cannot leak. */
    #loginPhotoCarousel.carousel-fade .carousel-item.active:not(.carousel-item-start):not(.carousel-item-end) {
      transition: none;
    }

    #loginPhotoCarousel.carousel-fade .active.carousel-item-start,
    #loginPhotoCarousel.carousel-fade .active.carousel-item-end {
      transition: opacity 0s 0.9s;
    }

    @media (prefers-reduced-motion: reduce) {
      #loginPhotoCarousel.carousel-fade .carousel-item,
      #loginPhotoCarousel.carousel-fade .active.carousel-item-start,
      #loginPhotoCarousel.carousel-fade .active.carousel-item-end {
        transition: none;
      }
    }

    /* Carousel fills the full photo container */
    #loginPhotoCarousel,
    #loginPhotoCarousel .carousel-inner,
    #loginPhotoCarousel .carousel-item {
      height: 100%;
      width: 100%;
    }

    /* Cover mode: uniform full-bleed framing on every photo slide */
    .auth-slide-img-cover {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      object-fit: cover;
      object-position: center;
      pointer-events: none;
      border: 0;
      outline: 0;
      user-select: none;
      -webkit-user-select: none;
      z-index: 1;
    }

    /* Gradient caption bar at the bottom of every slide (uniform height & position) */
    .auth-slide-caption {
      position: absolute;
      left: 0;
      right: 0;
      bottom: 0;
      padding: 1.5rem 2rem 3.25rem 2rem;
      background: linear-gradient(to top, rgba(16, 12, 14, 0.86) 0%, rgba(16, 12, 14, 0.56) 62%, transparent 100%);
      z-index: 15;
      pointer-events: none;
    }

    .auth-slide-caption-inner {
      display: flex;
      flex-direction: column;
      gap: 0.2rem;
      padding-right: 3rem;
    }

    .auth-slide-title {
      font-size: 1.1rem;
      font-weight: 700;
      color: #ffffff;
      letter-spacing: 0.01em;
      line-height: 1.2;
      text-shadow: 0 1px 4px rgba(0,0,0,0.5);
    }

    .auth-slide-sub {
      font-size: 0.78rem;
      color: rgba(255,255,255,0.86);
      font-weight: 500;
      text-shadow: 0 1px 3px rgba(0,0,0,0.4);
    }

    /* Position-only University Health Services Org Chart slide (same frame, no letterbox) */
    .auth-org-slide {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      background:
        radial-gradient(circle at 88% 10%, rgba(128, 0, 0, 0.1) 0%, transparent 40%),
        radial-gradient(circle at 10% 78%, rgba(128, 0, 0, 0.07) 0%, transparent 36%),
        linear-gradient(180deg, #fbf9f7 0%, #f1ece8 100%);
      color: #1f242b;
      z-index: 2;
      overflow: hidden;
    }

    [data-theme="dark"] .auth-org-slide {
      background:
        radial-gradient(circle at 88% 10%, rgba(163, 27, 27, 0.2) 0%, transparent 42%),
        radial-gradient(circle at 10% 78%, rgba(128, 0, 0, 0.16) 0%, transparent 38%),
        linear-gradient(180deg, #17181c 0%, #111216 100%);
      color: #f3f4f6;
    }

    .auth-org-inner {
      height: 100%;
      width: 100%;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      align-items: center;
      padding: clamp(1rem, 2.2vh, 1.75rem) clamp(1.25rem, 2.4vw, 2rem) 7.5rem;
      gap: clamp(0.5rem, 1.4vh, 1rem);
    }

    .auth-org-header {
      position: relative;
      width: 100%;
      max-width: 720px;
      display: flex;
      align-items: center;
      justify-content: center;
      min-height: clamp(54px, 7vh, 78px);
      flex-shrink: 0;
    }

    .auth-org-brand {
      position: absolute;
      left: 0;
      top: 50%;
      transform: translateY(-50%);
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 0.2rem;
      text-align: center;
    }

    .auth-org-logo {
      width: clamp(42px, 4.6vw, 62px);
      height: clamp(42px, 4.6vw, 62px);
      object-fit: contain;
      filter: drop-shadow(0 2px 6px rgba(0, 0, 0, 0.12));
    }

    .auth-org-institution {
      font-size: 0.58rem;
      font-weight: 700;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      color: #4b2326;
      max-width: 90px;
      line-height: 1.15;
    }

    [data-theme="dark"] .auth-org-institution {
      color: #e2cfd1;
    }

    .auth-org-heading {
      text-align: center;
      padding: 0 5.75rem;
    }

    .auth-org-title {
      margin: 0;
      font-size: clamp(1rem, 1.65vw, 1.5rem);
      font-weight: 800;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      color: #6f0d16;
      line-height: 1.15;
    }

    [data-theme="dark"] .auth-org-title {
      color: #f9fafb;
    }

    .auth-org-subtitle {
      margin: 0.2rem 0 0;
      font-size: clamp(0.68rem, 0.95vw, 0.88rem);
      font-weight: 600;
      letter-spacing: 0.16em;
      text-transform: uppercase;
      color: #5c6370;
    }

    [data-theme="dark"] .auth-org-subtitle {
      color: #b7bec9;
    }

    .auth-org-body {
      flex: 1 1 auto;
      width: 100%;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      min-height: 0;
      gap: clamp(0.55rem, 1.5vh, 1.1rem);
    }

    .auth-org-tree {
      width: 100%;
      max-width: 680px;
      display: flex;
      flex-direction: column;
      align-items: center;
    }

    .auth-org-tier {
      width: 100%;
      display: flex;
      justify-content: center;
    }

    .auth-org-tier--grid {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: clamp(0.5rem, 1.1vh, 0.85rem) clamp(0.55rem, 1.1vw, 0.9rem);
      width: 100%;
    }

    .auth-org-connector {
      position: relative;
      width: 100%;
      flex-shrink: 0;
    }

    .auth-org-connector--stem {
      height: clamp(14px, 2.2vh, 24px);
    }

    .auth-org-connector--stem::before {
      content: '';
      position: absolute;
      left: 50%;
      top: 0;
      bottom: 0;
      width: 2px;
      transform: translateX(-50%);
      background-color: rgba(128, 0, 0, 0.38);
    }

    [data-theme="dark"] .auth-org-connector--stem::before {
      background-color: rgba(240, 168, 168, 0.4);
    }

    .auth-org-connector--branch {
      height: clamp(18px, 2.8vh, 30px);
    }

    .auth-org-connector--branch::before {
      content: '';
      position: absolute;
      left: 50%;
      top: 0;
      bottom: 0;
      width: 2px;
      transform: translateX(-50%);
      background-color: rgba(128, 0, 0, 0.38);
    }

    .auth-org-connector--branch::after {
      content: '';
      position: absolute;
      left: 16.666%;
      right: 16.666%;
      top: 50%;
      bottom: 0;
      border-top: 2px solid rgba(128, 0, 0, 0.38);
      border-left: 2px solid rgba(128, 0, 0, 0.38);
      border-right: 2px solid rgba(128, 0, 0, 0.38);
      border-top-left-radius: 6px;
      border-top-right-radius: 6px;
    }

    [data-theme="dark"] .auth-org-connector--branch::before {
      background-color: rgba(240, 168, 168, 0.4);
    }

    [data-theme="dark"] .auth-org-connector--branch::after {
      border-color: rgba(240, 168, 168, 0.4);
    }

    .auth-org-node {
      display: flex;
      align-items: center;
      justify-content: center;
      text-align: center;
      border-radius: 10px;
      padding: clamp(0.5rem, 1.15vh, 0.8rem) clamp(0.65rem, 1.3vw, 1.15rem);
      box-shadow: 0 4px 14px rgba(24, 16, 18, 0.08);
    }

    .auth-org-node--level-1 {
      min-width: min(310px, 78%);
      background: linear-gradient(135deg, #8b0000 0%, #680008 100%);
      color: #ffffff;
      border: 1px solid rgba(255, 255, 255, 0.18);
    }

    .auth-org-node--level-2 {
      min-width: min(280px, 70%);
      background: linear-gradient(135deg, #a1121c 0%, #7d0911 100%);
      color: #ffffff;
      border: 1px solid rgba(255, 255, 255, 0.16);
    }

    .auth-org-node--level-3 {
      min-height: clamp(44px, 5.8vh, 58px);
      background-color: #ffffff;
      color: #2c1417;
      border: 1px solid rgba(128, 0, 0, 0.18);
      border-top: 3px solid var(--fu-maroon, #800000);
    }

    [data-theme="dark"] .auth-org-node--level-1 {
      background: linear-gradient(135deg, #981b1e 0%, #6d0e14 100%);
      border-color: rgba(255, 255, 255, 0.14);
      box-shadow: 0 6px 18px rgba(0, 0, 0, 0.35);
    }

    [data-theme="dark"] .auth-org-node--level-2 {
      background: linear-gradient(135deg, #2b2326 0%, #231c1f 100%);
      color: #f9fafb;
      border: 1px solid rgba(240, 168, 168, 0.32);
      box-shadow: 0 6px 18px rgba(0, 0, 0, 0.35);
    }

    [data-theme="dark"] .auth-org-node--level-3 {
      background-color: #1f2127;
      color: #f3f4f6;
      border: 1px solid rgba(255, 255, 255, 0.12);
      border-top: 3px solid #c53030;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.3);
    }

    .auth-org-node-title {
      font-size: clamp(0.72rem, 0.92vw, 0.88rem);
      font-weight: 700;
      letter-spacing: 0.03em;
      text-transform: uppercase;
      line-height: 1.25;
    }

    .auth-org-node--level-1 .auth-org-node-title {
      font-size: clamp(0.78rem, 1vw, 0.95rem);
    }

    .auth-org-emblem-wrap {
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    .auth-org-emblem {
      width: clamp(36px, 4vw, 50px);
      height: clamp(36px, 4vw, 50px);
      object-fit: contain;
      border-radius: 50%;
      background: #ffffff;
      padding: 3px;
      box-shadow: 0 3px 10px rgba(0, 0, 0, 0.12);
    }

    .auth-org-contacts-bar {
      width: 100%;
      max-width: 680px;
      flex-shrink: 0;
      background-color: rgba(128, 0, 0, 0.08);
      border: 1px solid rgba(128, 0, 0, 0.16);
      border-radius: 999px;
      padding: 0.45rem 1rem;
    }

    [data-theme="dark"] .auth-org-contacts-bar {
      background-color: rgba(255, 255, 255, 0.06);
      border-color: rgba(255, 255, 255, 0.12);
    }

    .auth-org-contacts {
      list-style: none;
      margin: 0;
      padding: 0;
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: center;
      gap: 0.35rem 1.25rem;
    }

    .auth-org-contact-item {
      display: inline-flex;
      align-items: center;
      gap: 0.38rem;
      font-size: clamp(0.68rem, 0.82vw, 0.8rem);
      font-weight: 600;
      color: #4b151a;
      letter-spacing: 0.01em;
    }

    [data-theme="dark"] .auth-org-contact-item {
      color: #f3d5d7;
    }

    .auth-org-contact-item .bi {
      font-size: 0.85rem;
      color: var(--fu-maroon, #800000);
    }

    [data-theme="dark"] .auth-org-contact-item .bi {
      color: #f0a8a8;
    }

    @media (max-height: 660px) {
      .auth-org-emblem-wrap {
        display: none;
      }
    }

    /* Mobile / tablet stacked carousel geometry (consistent frame height & spacing) */
    @media (max-width: 991.98px) {
      .auth-main-wrapper,
      .auth-main-wrapper > .row {
        min-height: 0;
      }

      .auth-photo-aside {
        min-height: 440px;
        height: 450px;
      }

      .auth-pane {
        min-height: 0;
        padding: 1.75rem 1.25rem 2rem;
      }

      .auth-slide-caption {
        padding: 1.25rem 1.25rem 2.95rem 1.25rem;
      }

      .auth-slide-title {
        font-size: 0.98rem;
      }

      .auth-slide-sub {
        font-size: 0.72rem;
      }

      .auth-carousel-indicators {
        bottom: 1.15rem;
      }

      .auth-carousel-pause {
        right: 1rem;
        bottom: 0.8rem;
      }

      .auth-org-inner {
        padding: 0.75rem 0.9rem 6.8rem;
        gap: 0.35rem;
      }

      .auth-org-header {
        min-height: 40px;
      }

      .auth-org-logo {
        width: 34px;
        height: 34px;
      }

      .auth-org-institution {
        display: none;
      }

      .auth-org-heading {
        padding: 0 2.75rem;
      }

      .auth-org-title {
        font-size: 0.88rem;
      }

      .auth-org-subtitle {
        font-size: 0.62rem;
        letter-spacing: 0.12em;
      }

      .auth-org-connector--stem {
        height: 10px;
      }

      .auth-org-connector--branch {
        height: 14px;
      }

      .auth-org-tier--grid {
        gap: 0.35rem;
      }

      .auth-org-node {
        border-radius: 7px;
        padding: 0.35rem 0.45rem;
      }

      .auth-org-node--level-1,
      .auth-org-node--level-2 {
        min-width: 210px;
      }

      .auth-org-node--level-3 {
        min-height: 36px;
      }

      .auth-org-node-title,
      .auth-org-node--level-1 .auth-org-node-title {
        font-size: 0.62rem;
        letter-spacing: 0.02em;
      }

      .auth-org-emblem-wrap {
        display: none;
      }

      .auth-org-contacts-bar {
        border-radius: 10px;
        padding: 0.3rem 0.6rem;
      }

      .auth-org-contacts {
        gap: 0.2rem 0.75rem;
      }

      .auth-org-contact-item {
        font-size: 0.62rem;
      }
    }

    /* Custom pill indicator dots (pill shape, brand maroon) */
    .auth-carousel-indicators {
      bottom: 1.5rem;
      margin-bottom: 0;
      z-index: 20;
      gap: 6px;
      justify-content: center;
    }

    #loginPhotoCarousel .auth-carousel-indicators [data-bs-target] {
      width: 24px;
      height: 6px;
      border-radius: 999px;
      background-color: rgba(255,255,255,0.5);
      border: 0;
      padding: 0;
      opacity: 1;
      transition: width 0.3s ease, background-color 0.3s ease;
    }

    #loginPhotoCarousel .auth-carousel-indicators [data-bs-target].active {
      width: 40px;
      background-color: #ffffff;
    }

    /* WCAG 2.2 SC 2.2.2 slideshow Pause/Play control */
    .auth-carousel-pause {
      position: absolute;
      right: 1.25rem;
      bottom: 1.05rem;
      z-index: 25;
      width: 2rem;
      height: 2rem;
      padding: 0;
      border: 1px solid rgba(255, 255, 255, 0.35);
      border-radius: 999px;
      background-color: rgba(0, 0, 0, 0.52);
      color: #ffffff;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      backdrop-filter: blur(4px);
      transition: background-color 0.15s ease, border-color 0.15s ease;
    }

    .auth-carousel-pause:hover {
      background-color: rgba(0, 0, 0, 0.72);
      border-color: rgba(255, 255, 255, 0.65);
    }

    .auth-carousel-pause:focus-visible {
      outline: 2px solid #ffffff;
      outline-offset: 2px;
    }

    /* The floating wrapper must not block nearby controls with its padding. */
    .auth-theme-control { pointer-events: none; z-index: 1050; }

    /* The login toggle reuses the app header's .header-action control, so its
       surface, border, and icon colors come from the shared theme tokens. */
    .auth-theme-toggle {
      pointer-events: auto;
      padding: 0;
      gap: 0;
      line-height: 1;
    }

    .auth-theme-toggle > .bi {
      width: 1em;
      height: 1em;
      margin: 0;
      flex: 0 0 auto;
      line-height: 1;
    }

    .auth-theme-toggle > .bi::before {
      display: block;
      vertical-align: 0;
      line-height: 1;
    }

    .auth-theme-toggle .theme-icon-light {
      display: none;
    }

    [data-theme="dark"] .auth-theme-toggle .theme-icon-dark {
      display: none;
    }

    [data-theme="dark"] .auth-theme-toggle .theme-icon-light {
      display: block;
    }


    .auth-signin-form .form-control {
      height: 42px;
      min-height: 42px;
      padding: 0.5rem 0.85rem;
      border-radius: 8px;
      border: 1px solid #cfd5df;
      background-color: #ffffff;
      color: #111827;
      font-family: var(--default-font);
      font-size: 0.875rem;
      line-height: 1.5;
      transition: border-color 0.14s ease, box-shadow 0.14s ease, background-color 0.14s ease;
    }

    .auth-signin-form .form-control:hover:not(:focus):not(.is-invalid) {
      border-color: #9ca3af;
    }

    .auth-signin-form .form-control::placeholder {
      font-size: 0.875rem;
      color: #8b93a1;
    }

    .auth-signin-form .form-control:focus {
      border-color: var(--fu-maroon);
      box-shadow: 0 0 0 3px rgba(128, 0, 0, 0.14);
      background-color: #ffffff;
    }

    [data-theme="dark"] .auth-signin-form .form-control {
      background-color: #161616;
      border-color: rgba(255, 255, 255, 0.18);
      color: #f3f4f6;
    }

    [data-theme="dark"] .auth-signin-form .form-control:hover:not(:focus):not(.is-invalid) {
      border-color: rgba(255, 255, 255, 0.3);
    }

    [data-theme="dark"] .auth-signin-form .form-control::placeholder {
      color: #7c8491;
    }

    [data-theme="dark"] .auth-signin-form .form-control:focus {
      background-color: #1b1b1b;
      border-color: #e08a8a;
      box-shadow: 0 0 0 3px rgba(224, 138, 138, 0.2);
    }

    .auth-signin-form .form-control:-webkit-autofill,
    .auth-signin-form .form-control:-webkit-autofill:hover,
    .auth-signin-form .form-control:-webkit-autofill:focus,
    .auth-signin-form .form-control:-webkit-autofill:active,
    .auth-signin-form .form-control:autofill {
      font-family: var(--default-font) !important;
      font-size: 0.875rem !important;
      line-height: 1.5 !important;
    }

    .auth-signin-form .form-control:-webkit-autofill::first-line,
    .auth-signin-form .form-control:autofill::first-line {
      font-family: var(--default-font) !important;
      font-size: 0.875rem !important;
      font-weight: 400 !important;
      line-height: 1.5 !important;
    }

    /* Seamless Password Field with Embedded Eye Toggle */
    .password-field-wrapper {
      position: relative;
      width: 100%;
    }

    .password-field-wrapper .form-control {
      padding-right: 2.75rem !important;
    }

    .password-toggle-btn {
      position: absolute;
      right: 0.4rem;
      top: 50%;
      transform: translateY(-50%);
      width: 30px;
      height: 30px;
      background: transparent;
      border: none;
      padding: 0;
      border-radius: 6px;
      color: #64748b;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      transition: background-color 0.14s ease, color 0.14s ease;
      z-index: 5;
    }

    .password-toggle-btn:hover {
      background-color: rgba(15, 23, 42, 0.06);
      color: #111827;
    }

    [data-theme="dark"] .password-toggle-btn {
      color: #9ca3af;
    }

    [data-theme="dark"] .password-toggle-btn:hover {
      background-color: rgba(255, 255, 255, 0.08);
      color: #f3f4f6;
    }

    .password-toggle-btn:focus-visible {
      outline: 2px solid var(--fu-maroon, #800000);
      outline-offset: 1px;
    }

    /* Sign In Primary Button */
    .auth-signin-form .auth-submit-btn {
      height: 42px;
      min-height: 42px;
      padding: 0 1.25rem;
      border-radius: 8px;
      border: 1px solid transparent;
      background-color: var(--fu-maroon, #800000);
      color: #ffffff;
      font-size: 0.9rem;
      font-weight: 600;
      letter-spacing: 0.01em;
      box-shadow: none !important;
      transition: background-color 0.14s ease, border-color 0.14s ease, box-shadow 0.14s ease;
    }

    .auth-signin-form .auth-submit-btn:hover {
      background-color: var(--fu-maroon-hover, #6b0000);
      color: #ffffff;
    }

    .auth-signin-form .auth-submit-btn:active {
      background-color: var(--fu-maroon-active, #5a0000);
      color: #ffffff;
    }

    .auth-signin-form .auth-submit-btn:focus-visible {
      outline: none;
      box-shadow: 0 0 0 3px rgba(128, 0, 0, 0.24) !important;
    }

    [data-theme="dark"] .auth-signin-form .auth-submit-btn {
      background-color: #8f1616;
      border-color: rgba(255, 255, 255, 0.1);
      color: #ffffff;
    }

    [data-theme="dark"] .auth-signin-form .auth-submit-btn:hover {
      background-color: #a31b1b;
      border-color: rgba(255, 255, 255, 0.16);
    }

    [data-theme="dark"] .auth-signin-form .auth-submit-btn:active {
      background-color: #7a1212;
    }

    [data-theme="dark"] .auth-signin-form .auth-submit-btn:focus-visible {
      box-shadow: 0 0 0 3px rgba(224, 138, 138, 0.28) !important;
    }

    .social-dock {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 0.25rem;
      width: 100%;
      background: rgba(248, 249, 250, 0.9);
      border: 1px solid #e9ecef;
      border-radius: 2rem;
      padding: 0.375rem;
      box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
    }

    .social-item {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      gap: 0.4rem;
      padding: 0.65rem 0.25rem;
      border-radius: 1.6rem;
      text-decoration: none;
      color: #6c757d;
      min-width: 0;
      width: 100%;
      transition: all 0.15s ease-in-out;
    }

    .social-item:hover {
      background: #ffffff;
      color: #1a1a1a;
      box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08);
      transform: translateY(-2px);
    }

    .social-label {
      font-size: 0.72rem;
      font-weight: 600;
      line-height: 1.2;
      text-align: center;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
      max-width: 100%;
    }

    .social-seal {
      width: 44px;
      height: 44px;
      border-radius: 50%;
      background: #ffffff;
      padding: 2px;
      box-shadow: 0 1px 4px rgba(0, 0, 0, 0.1);
      display: flex;
      align-items: center;
      justify-content: center;
    }

    .social-seal img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      border-radius: 50%;
    }

    .no-select {
      user-select: none;
      -webkit-user-select: none;
    }
  </style>

  <?= $this->renderSection('styles') ?>
</head>

<body>
  <?= $this->renderSection('content') ?>

  <script src="<?= base_url('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') ?>"></script>
  <script src="<?= base_url('assets/js/loading.js') ?>"></script>
  <script src="<?= base_url('assets/js/form-loading.js') ?>"></script>
  <script src="<?= base_url('assets/js/csrf.js') ?>"></script>
  <?= $this->renderSection('scripts') ?>
</body>

</html>
