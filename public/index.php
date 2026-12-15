<?php
declare(strict_types=1);
require __DIR__ . '/locate_app.php';
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$clinicNow = new DateTimeImmutable(CLINIC_TODAY . ' ' . CLINIC_TIME);
$clinicDate = $clinicNow->format('D j M Y, H:i');
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ShifaCare - AI Clinic Booking Assistant</title>
  <link rel="preload" href="assets/fonts/dm-sans-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="assets/css/tailwind.css">
  <link rel="stylesheet" href="assets/css/style.css">
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 16 16%22%3E%3Crect width=%2216%22 height=%2216%22 rx=%223%22 fill=%22%236D28D9%22/%3E%3Cpath d=%22M7 3h2v4h4v2H9v4H7V9H3V7h4z%22 fill=%22white%22/%3E%3C/svg%3E">
</head>
<body class="bg-canvas text-plum font-sans antialiased">

<!-- Reusable logo -->
<template id="tpl-logo">
  <div class="flex items-center gap-3">
    <div class="logo-mark w-10 h-10 rounded-md bg-violet-700 flex items-center justify-center shrink-0">
      <svg viewBox="0 0 24 24" class="w-6 h-6" aria-hidden="true"><path d="M10 4h4v6h6v4h-6v6h-4v-6H4v-4h6z" fill="#fff"/></svg>
    </div>
    <div class="leading-tight">
      <div class="text-xl font-bold tracking-tight text-plum">ShifaCare</div>
      <div class="text-[10px] font-semibold uppercase tracking-[.16em] text-violet-700">Family Clinic</div>
    </div>
  </div>
</template>

<!-- Botanical line art (original, decorative) -->
<template id="tpl-leaf">
  <svg viewBox="0 0 160 220" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" aria-hidden="true">
    <path d="M80 218C78 170 82 120 96 70 104 42 116 20 130 4"/>
    <path d="M84 170c-22-6-40-22-48-46 22 2 42 18 48 46z"/>
    <path d="M86 132c20-8 36-26 40-50-22 6-38 24-40 50z"/>
    <path d="M90 100c-18-6-32-20-36-40 18 2 32 16 36 40z"/>
    <path d="M100 66c16-8 28-22 30-42-18 6-28 22-30 42z"/>
    <path d="M82 200c-20 2-40-6-52-22 20-4 40 4 52 22z"/>
  </svg>
</template>

<div id="global-error" class="hidden fixed top-3 left-1/2 -translate-x-1/2 z-50 w-[calc(100%-2rem)] max-w-xl">
  <div class="bg-red-50 border border-red-200 text-red-700 rounded-lg px-4 py-3 text-sm shadow-card" id="global-error-text"></div>
</div>

<!-- =============================== LOGIN =============================== -->
<main id="view-login" class="hidden min-h-screen grid lg:grid-cols-[52fr_48fr]">
  <section class="relative bg-canvas px-6 sm:px-12 lg:px-24 py-8 flex flex-col overflow-hidden lg:border-r border-line">
    <div data-slot="logo"></div>
    <div class="flex-1 flex items-center py-10">
      <div class="w-full max-w-[460px] relative z-10">
        <p class="eyebrow">Private family healthcare · Islamabad</p>
        <h1 class="mt-4 text-[40px] sm:text-[52px] leading-[1.05] font-bold tracking-tight text-plum">Thoughtful care,<br><span class="text-violet-700">beautifully simple.</span></h1>
        <p class="mt-5 text-[15px] leading-relaxed text-muted">Book and manage appointments with your trusted family doctors, guided by our private clinic assistant.</p>
        <p class="mt-4 inline-flex items-center gap-2 text-xs font-semibold text-violet-700 bg-violet-50 border border-violet-200 rounded-full px-3 py-1" id="login-clinic-date">Clinic date: <?= $e($clinicDate) ?></p>

        <form id="login-form" class="mt-7 space-y-4" novalidate>
          <div>
            <label for="login-email" class="label">Email address</label>
            <div class="relative mt-2">
              <span class="absolute left-3 top-1/2 -translate-y-1/2 text-muted" data-icon="mail"></span>
              <input id="login-email" type="email" autocomplete="username" required placeholder="bilal@shifacare.example" class="input pl-10">
            </div>
          </div>
          <div>
            <label for="login-password" class="label">Password</label>
            <input id="login-password" type="password" autocomplete="current-password" required placeholder="Enter your password" class="input mt-2">
          </div>
          <p id="login-error" class="hidden text-sm text-red-600 bg-red-50 border border-red-200 rounded-md px-3 py-2" role="alert"></p>
          <button id="login-btn" type="submit" class="btn-primary w-full h-12 text-sm">
            <span id="login-btn-text">Sign in to ShifaCare</span><span data-icon="chevron-right"></span>
          </button>
          <p class="text-center text-xs text-muted">Demo password for all accounts: <strong class="text-plum">Demo123!</strong></p>
        </form>
      </div>
    </div>
    <p class="text-xs text-muted relative z-10">ShifaCare Family Clinic · Islamabad</p>
    <div class="leaf absolute -bottom-6 left-2 w-40 text-violet-200 pointer-events-none" data-slot="leaf"></div>
  </section>

  <section class="bg-white px-6 sm:px-12 lg:px-16 py-8 flex flex-col">
    <div class="flex justify-end text-xs text-muted items-center gap-2"><span class="w-2 h-2 rounded-full bg-green-600"></span><span>Clinic open today · 10:00 to 18:00</span></div>
    <div class="flex-1 flex items-center py-8">
      <div class="w-full max-w-[556px]">
        <p class="eyebrow">Demo access</p>
        <div class="flex items-end justify-between border-b border-line pb-3 mt-2">
          <h2 class="text-[30px] font-bold tracking-tight">Choose a profile</h2>
          <span class="text-[40px] font-bold text-violet-200 leading-none">05</span>
        </div>
        <div id="demo-buttons" class="mt-5 space-y-2.5"></div>
        <div class="relative mt-6 bg-plum text-white rounded-lg p-6 overflow-hidden">
          <p class="text-xl font-semibold">Care that listens before it answers.</p>
          <p class="mt-1 text-xs text-white/80">Secure appointments, clear confirmations, and the people you trust.</p>
          <div class="leaf absolute -right-4 -bottom-10 w-24 text-white/20 pointer-events-none" data-slot="leaf"></div>
        </div>
      </div>
    </div>
  </section>
</main>

<!-- =============================== APP SHELL =============================== -->
<div id="view-app" class="hidden"><div class="min-h-screen lg:flex">
  <!-- Sidebar (desktop) / drawer (mobile) -->
  <div id="drawer-overlay" class="hidden fixed inset-0 bg-plum/40 z-30 lg:hidden"></div>
  <aside id="sidebar" class="fixed lg:sticky top-0 left-0 z-40 h-screen w-64 lg:w-56 bg-white border-r border-line flex flex-col -translate-x-full lg:translate-x-0 transition-transform">
    <div class="px-5 pt-5 pb-4 border-b border-line" data-slot="logo"></div>
    <nav id="nav-list" class="flex-1 px-3 py-4 space-y-1"></nav>
    <div class="px-3 pb-5 border-t border-line pt-3">
      <button id="logout-btn" type="button" class="nav-item w-full"><span data-icon="log-out"></span><span>Logout</span></button>
      <p class="px-3 mt-3 text-[10px] leading-snug text-muted">ShifaCare Family Clinic<br>Islamabad</p>
    </div>
  </aside>

  <div class="flex-1 min-w-0">
    <!-- Top bar -->
    <header class="sticky top-0 z-20 h-16 bg-white/95 backdrop-blur border-b border-line flex items-center justify-between px-4 sm:px-8">
      <div class="flex items-center gap-3">
        <button id="menu-btn" type="button" class="lg:hidden text-violet-700 p-1 -ml-1" aria-label="Open menu"><span data-icon="menu" data-size="w-6 h-6"></span></button>
        <span class="text-violet-700" data-icon="calendar"></span>
        <span id="clinic-date" class="text-[11px] font-semibold uppercase tracking-[.14em] text-violet-700">Clinic date: <?= $e($clinicDate) ?></span>
      </div>
      <div class="flex items-center gap-3">
        <span id="user-avatar" class="avatar w-8 h-8 text-[11px]"></span>
        <div class="hidden sm:block leading-tight">
          <div id="user-name" class="text-[13px] font-bold"></div>
          <div id="user-sub" class="text-[10px] text-muted"></div>
        </div>
      </div>
    </header>

    <!-- ============ PATIENT ============ -->
    <main id="view-patient" class="hidden relative px-4 sm:px-8 py-6 sm:py-8">
      <div class="leaf absolute right-6 top-4 w-28 text-violet-200 pointer-events-none hidden md:block" data-slot="leaf"></div>
      <p class="eyebrow" id="greet-eyebrow">Tuesday morning at ShifaCare</p>
      <h1 class="mt-2 text-[32px] sm:text-[44px] leading-[1.1] font-bold tracking-tight" id="greet-title">Good morning.</h1>
      <p class="mt-1 text-[17px] text-muted">A little care goes a long way.</p>

      <div class="mt-6 grid gap-5 xl:grid-cols-[minmax(0,1.57fr)_minmax(0,1fr)]">
        <div class="space-y-5 min-w-0">
          <!-- Chat -->
          <section class="card p-0 flex flex-col" id="chat-card">
            <div class="px-5 pt-4 pb-3 border-b border-line flex items-start justify-between">
              <div>
                <p class="eyebrow">Private assistant</p>
                <h2 class="card-title mt-1">Appointment conversation</h2>
              </div>
              <span class="flex items-center gap-1.5 text-[11px] text-muted mt-1"><span id="ai-dot" class="w-2 h-2 rounded-full bg-green-600"></span><span id="ai-status">Available</span></span>
            </div>
            <div id="chat-log" class="h-[420px] sm:h-[460px] overflow-y-auto px-5 py-4 space-y-3" aria-live="polite"></div>
            <div class="border-t border-line px-5 py-4 space-y-3">
              <div class="flex gap-1.5 overflow-x-auto no-scrollbar" id="prompt-chips">
                <button type="button" class="chip" data-prompt="Book Dr. Nadia on Friday at 11">Book an appointment</button>
                <button type="button" class="chip" data-prompt="Move my appointment to Friday, same time">Reschedule</button>
                <button type="button" class="chip" data-prompt="Cancel my appointment">Cancel appointment</button>
                <button type="button" class="chip" data-prompt="Parson busy hoon, Friday kar do">Roman Urdu</button>
              </div>
              <form id="chat-form" class="flex gap-2">
                <input id="chat-input" maxlength="500" autocomplete="off" placeholder="Ask me to book or manage an appointment..." class="input h-10 text-[13px] flex-1 min-w-0">
                <button id="chat-send" class="btn-primary h-10 px-4 text-[13px] shrink-0"><span data-icon="send"></span><span>Send</span></button>
              </form>
            </div>
          </section>

          <!-- Doctors -->
          <section class="card" id="doctors-card">
            <div class="flex items-center justify-between border-b border-line pb-3">
              <h2 class="card-title">Our doctors</h2>
              <span class="meta-label">Clinic schedule</span>
            </div>
            <div id="doctor-list" class="mt-4 grid gap-3 sm:grid-cols-3"></div>
          </section>
        </div>

        <div class="space-y-5 min-w-0">
          <!-- Next appointment -->
          <section class="card" id="next-card">
            <div class="flex items-center justify-between border-b border-line pb-3">
              <h2 class="card-title">Your next appointment</h2>
              <span class="meta-label">Next visit</span>
            </div>
            <div id="next-appointment" class="mt-4"></div>
          </section>

          <!-- My appointments -->
          <section class="card" id="my-appointments-card">
            <div class="flex items-center justify-between border-b border-line pb-3">
              <h2 class="card-title">My appointments</h2>
              <span class="meta-label" id="my-count"></span>
            </div>
            <ul id="my-appointments" class="divide-y divide-line"></ul>
          </section>

          <!-- Urgent -->
          <section class="rounded-lg border border-red-200 bg-red-50 p-4 flex gap-3">
            <span class="w-6 h-6 rounded-full bg-red-600 text-white flex items-center justify-center shrink-0 text-sm font-bold">!</span>
            <div>
              <p class="text-lg font-bold text-red-700">Need urgent help?</p>
              <p class="text-xs text-red-700 mt-0.5">Chest pain or difficulty breathing: call 1122 immediately or go to the nearest emergency department.</p>
            </div>
          </section>
        </div>
      </div>
    </main>

    <!-- ============ RECEPTION ============ -->
    <main id="view-reception" class="hidden px-4 sm:px-8 py-6 sm:py-8">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <p class="eyebrow">Reception workspace</p>
          <h1 class="mt-2 text-[30px] sm:text-[38px] leading-[1.1] font-bold tracking-tight">Today at the clinic</h1>
          <p class="mt-1 text-sm text-muted">Appointments, patients and recent changes.</p>
        </div>
        <button id="refresh-btn" type="button" class="btn-secondary h-11 px-4 text-sm"><span data-icon="rotate-ccw"></span><span>Refresh</span></button>
      </div>

      <div class="mt-6 grid gap-3 grid-cols-2 xl:grid-cols-4" id="kpis"></div>

      <section class="card p-0 mt-5" id="appointments-section">
        <div class="px-5 pt-4 pb-3 flex items-center justify-between">
          <h2 class="card-title">Appointment register</h2>
          <span class="meta-label" id="record-count">0 records</span>
        </div>
        <div class="px-5 pb-4 flex flex-wrap gap-2">
          <div class="relative w-full sm:w-80">
            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-muted" data-icon="search"></span>
            <input id="filter-search" type="search" placeholder="Search patient or doctor" class="input h-9 pl-9 text-[13px] bg-tile border-transparent">
          </div>
          <select id="filter-doctor" class="select" aria-label="Filter by doctor"><option value="">All doctors</option></select>
          <select id="filter-date" class="select" aria-label="Filter by date"><option value="">Any date</option></select>
          <select id="filter-status" class="select" aria-label="Filter by status">
            <option value="">All statuses</option><option value="BOOKED">Booked</option><option value="CANCELLED">Cancelled</option>
          </select>
          <button id="filter-clear" type="button" class="text-xs font-semibold text-violet-700 underline underline-offset-2 px-1">Clear filters</button>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[760px] text-[13px]">
            <thead class="bg-canvas border-y border-line">
              <tr class="text-left">
                <th class="th pl-5">Patient</th><th class="th">Doctor</th><th class="th">Specialty</th><th class="th">Date</th><th class="th">Time</th><th class="th pr-5">Status</th>
              </tr>
            </thead>
            <tbody id="reception-table" class="divide-y divide-line"></tbody>
          </table>
        </div>
        <div class="px-5 py-3 border-t border-line flex justify-between text-[11px] text-muted">
          <span id="showing-count"></span><span>Updates every 10 seconds</span>
        </div>
      </section>

      <div class="mt-5 grid gap-5 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <section class="card" id="history-section">
          <div class="flex items-center justify-between border-b border-line pb-3">
            <h2 class="card-title">Change history</h2>
            <span class="meta-label">Latest activity</span>
          </div>
          <ul id="history-list" class="mt-4 grid gap-3 sm:grid-cols-2"></ul>
        </section>
        <section class="card">
          <p class="eyebrow">Demo controls</p>
          <h2 class="card-title mt-1">Restore clinic data</h2>
          <p class="mt-2 text-[13px] text-muted">Return appointments and chat history to the original challenge data.</p>
          <p id="reception-msg" class="hidden mt-3 text-[13px] rounded-md px-3 py-2"></p>
          <button id="reset-btn" type="button" class="btn-danger-outline w-full h-10 mt-4 text-[13px]"><span data-icon="rotate-ccw"></span><span id="reset-btn-text">Reset Demo Data</span></button>
        </section>
      </div>
    </main>
  </div>
</div></div>

<script src="assets/js/icons.js"></script>
<script src="assets/js/api.js"></script>
<script src="assets/js/app.js"></script>
</body>
</html>
