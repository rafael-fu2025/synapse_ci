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
    .auth-privacy-consent {
      margin-bottom: 1.1rem;
      font-size: 0.8125rem;
      color: #4b5563;
    }
    [data-theme="dark"] .auth-privacy-consent {
      color: #d1d5db;
    }
    .auth-privacy-consent .form-check-input {
      cursor: pointer;
    }
    .auth-privacy-consent .form-check-label {
      cursor: pointer;
      line-height: 1.4;
    }
    .auth-privacy-inline-link {
      font-size: inherit;
      font-weight: 600;
      color: var(--fu-maroon, #800000);
      text-decoration: underline;
      text-underline-offset: 2px;
      border: 0;
      background: transparent;
      padding: 0;
      cursor: pointer;
      vertical-align: baseline;
    }
    .auth-privacy-inline-link:hover,
    .auth-privacy-inline-link:focus-visible {
      color: var(--fu-maroon-hover, #6b0000);
    }
    [data-theme="dark"] .auth-privacy-inline-link {
      color: #f0a8a8;
    }
    [data-theme="dark"] .auth-privacy-inline-link:hover,
    [data-theme="dark"] .auth-privacy-inline-link:focus-visible {
      color: #fecaca;
    }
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

    /* Slide images: two-layer system — blurred bg + contained foreground */
    .auth-slide-img-bg {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      object-fit: cover;
      transform: scale(1.12);
      filter: blur(22px) brightness(0.72);
      pointer-events: none;
      border: 0;
      outline: 0;
      user-select: none;
      -webkit-user-select: none;
      z-index: 0;
    }

    /* Cover mode: crisp, full-bleed, NO blur */
    .auth-slide-img-cover {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      object-fit: cover;
      pointer-events: none;
      border: 0;
      outline: 0;
      user-select: none;
      -webkit-user-select: none;
      z-index: 1;
    }

    .auth-slide-img-fg {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      object-fit: contain;
      pointer-events: none;
      border: 0;
      outline: 0;
      user-select: none;
      -webkit-user-select: none;
      z-index: 2;
    }

    /* Outrank NiceAdmin's dark-mode img:not(...) filter, which would remove blur. */
    [data-theme="dark"] #loginPhotoCarousel .auth-slide-img-bg {
      filter: blur(22px) brightness(0.95) opacity(1);
    }

    /* Gradient caption bar at the bottom of each slide */
    .auth-slide-caption {
      position: absolute;
      left: 0;
      right: 0;
      bottom: 0;
      padding: 2rem 2rem 3.5rem 2rem;
      background: linear-gradient(to top, rgba(0,0,0,0.72) 0%, transparent 100%);
      z-index: 15;
      pointer-events: none;
    }

    .auth-slide-caption-inner {
      display: flex;
      flex-direction: column;
      gap: 0.25rem;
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
      font-size: 0.75rem;
      color: rgba(255,255,255,0.8);
      font-weight: 500;
      text-shadow: 0 1px 3px rgba(0,0,0,0.4);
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
