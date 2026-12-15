/**
 * ShifaCare API client - reusable by the Figma-based frontend.
 * All calls return the parsed JSON body: { ok, message?, data?, error? }.
 * The CSRF token is taken from every response that carries one.
 */
(function (global) {
  'use strict';

  const API_URL = 'api.php';
  let csrfToken = null;

  async function request(action, { method = 'GET', body = null, query = null } = {}) {
    const params = new URLSearchParams({ action, ...(query || {}) });
    const headers = { Accept: 'application/json' };
    const options = { method, headers, credentials: 'same-origin' };
    if (method !== 'GET') {
      if (!csrfToken) await refreshCsrf();
      headers['Content-Type'] = 'application/json';
      headers['X-CSRF-Token'] = csrfToken || '';
      options.body = JSON.stringify(body || {});
    }

    let response;
    try {
      response = await fetch(`${API_URL}?${params.toString()}`, options);
    } catch (networkError) {
      return { ok: false, status: 0, error: { code: 'NETWORK_ERROR', message: 'Cannot reach the clinic server. Check your internet connection.' } };
    }

    let json;
    try {
      json = await response.json();
    } catch (parseError) {
      return { ok: false, status: response.status, error: { code: 'BAD_RESPONSE', message: 'The server sent an unexpected response.' } };
    }
    json.status = response.status;
    if (json.data && json.data.csrf_token) csrfToken = json.data.csrf_token;

    // Security token expired (e.g. after logout in another tab): refresh once and retry.
    if (!json.ok && json.error && json.error.code === 'CSRF_INVALID' && !request._retrying) {
      request._retrying = true;
      await refreshCsrf();
      const retry = await request(action, { method, body, query });
      request._retrying = false;
      return retry;
    }
    return json;
  }

  async function refreshCsrf() {
    const state = await request('state');
    return state;
  }

  global.ShifaAPI = {
    state: () => request('state'),
    health: () => request('health'),
    login: (email, password) => request('login', { method: 'POST', body: { email, password } }),
    logout: () => request('logout', { method: 'POST' }),
    chat: (message) => request('chat', { method: 'POST', body: { message } }),
    interpret: (message) => request('interpret', { method: 'POST', body: { message } }),
    confirm: (card) => request('confirm', { method: 'POST', body: { token: card.token || null, pending_id: card.pending_id, decision: 'confirm' } }),
    rejectProposal: (card) => request('confirm', { method: 'POST', body: { token: card.token || null, pending_id: card.pending_id, decision: 'cancel' } }),
    doctors: () => request('doctors'),
    appointments: (filters) => request('appointments', { query: filters || {} }),
    history: () => request('history'),
    reset: () => request('reset', { method: 'POST' }),
  };
})(window);
