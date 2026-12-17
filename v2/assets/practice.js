(() => {
  'use strict';
  const config = window.FBV2_PRACTICE;
  if (!config) return;
  const status = document.getElementById('activity-status');
  const tabs = [...document.querySelectorAll('[data-tab]')];
  const buttons = [...document.querySelectorAll('[data-tab-button]')];
  let scrollAnimation = null;
  let timerStarted = 0;
  let timerTicker = 0;
  let reader = null;

  function showMessage(message, error = false) {
    status.textContent = message;
    status.dataset.state = error ? 'error' : 'ok';
  }
  async function request(action, extra = {}) {
    const response = await fetch(`${config.baseUrl}/api.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': config.csrf },
      body: JSON.stringify({ action, version_id: config.versionId, ...extra }),
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || 'Unable to save your work.');
    return data;
  }
  async function save(activity, extra = {}) {
    showMessage('Saving your result…');
    try {
      const data = await request('attempt', {
        assignment_id: config.assignmentId, item_id: config.itemId,
        activity, finished: true,
        request_key: window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}`,
        ...extra,
      });
      let message = 'Activity saved.';
      if (activity === 'timer') message = `Timed reading saved: estimated ${Math.round(Number(data.attempt.wpm))} WPM.`;
      if (activity === 'quiz') message = `Quiz saved: ${data.attempt.quiz_correct}/${data.attempt.quiz_total} correct (${data.attempt.score_pct}%).`;
      if (data.progress?.complete) message += ` Assignment complete: ${data.progress.grade_pct}%.`;
      else if (data.progress) message += ` ${data.progress.completed_count} of ${data.progress.required_count} required activities complete.`;
      showMessage(message);
      return data;
    } catch (error) {
      showMessage(error.message, true);
      return null;
    }
  }
  function selectTab(name) {
    if (scrollAnimation && name !== 'scroller') { scrollAnimation.cancel(); scrollAnimation = null; }
    tabs.forEach(tab => { tab.hidden = tab.dataset.tab !== name; });
    buttons.forEach(button => { button.setAttribute('aria-selected', button.dataset.tabButton === name ? 'true' : 'false'); });
    showMessage('');
    if (name === 'chunks' && config.initialChunks && !reader) mountReader(config.initialChunks);
  }
  buttons.forEach(button => button.addEventListener('click', () => selectTab(button.dataset.tabButton)));

  document.getElementById('finish-reading')?.addEventListener('click', async event => {
    if (await save('reading')) event.currentTarget.disabled = true;
  });
  document.getElementById('finish-vocab')?.addEventListener('click', async event => {
    if (await save('vocab')) event.currentTarget.disabled = true;
  });
  const quiz = document.getElementById('quiz-form');
  quiz?.addEventListener('submit', async event => {
    event.preventDefault();
    const answers = {};
    for (let i = 0; i < config.quizCount; i++) {
      const checked = quiz.querySelector(`input[name="question_${i}"]:checked`);
      if (!checked) { showMessage('Answer every question before submitting.', true); return; }
      answers[i] = Number(checked.value);
    }
    await save('quiz', { answers });
  });

  const clock = document.getElementById('timer-clock');
  const start = document.getElementById('timer-start');
  const stop = document.getElementById('timer-stop');
  function clockText(ms) {
    const seconds = Math.floor(ms / 1000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
  }
  start?.addEventListener('click', () => {
    timerStarted = performance.now();
    start.hidden = true; stop.hidden = false;
    clock.textContent = '0:00';
    clearInterval(timerTicker);
    timerTicker = setInterval(() => { clock.textContent = clockText(performance.now() - timerStarted); }, 250);
  });
  stop?.addEventListener('click', async () => {
    if (!timerStarted) return;
    const duration = Math.max(1000, Math.round(performance.now() - timerStarted));
    clearInterval(timerTicker);
    timerStarted = 0;
    stop.hidden = true; start.hidden = false;
    clock.textContent = clockText(duration);
    await save('timer', { duration_ms: duration });
  });

  const scrollBody = document.getElementById('scroll-body');
  const scrollWindow = document.getElementById('scroll-window');
  document.getElementById('start-scroll')?.addEventListener('click', () => {
    const input = document.getElementById('scroll-wpm');
    const pace = Math.min(1000, Math.max(50, Number.parseInt(input.value, 10) || 250));
    input.value = pace;
    if (scrollAnimation) scrollAnimation.cancel();
    const from = scrollWindow.clientHeight;
    const to = -scrollBody.scrollHeight;
    const duration = Math.max(5000, Math.round(config.wordCount / pace * 60000));
    scrollAnimation = scrollBody.animate([{ transform: `translateY(${from}px)` }, { transform: `translateY(${to}px)` }], { duration, easing: 'linear', fill: 'forwards' });
    scrollAnimation.onfinish = async () => { scrollAnimation = null; await save('scroller', { target_wpm: pace }); };
    showMessage(`Scrolling at a target of ${pace} WPM.`);
  });
  document.getElementById('reset-scroll')?.addEventListener('click', () => {
    if (scrollAnimation) { scrollAnimation.cancel(); scrollAnimation = null; }
    scrollBody.style.transform = '';
    showMessage('Scroller reset.');
  });

  function mountReader(chunks) {
    reader?.destroy();
    reader = window.FBV2Reader.mount(document.getElementById('chunk-reader'), {
      text: config.text, chunks,
      onComplete: async result => { await save('chunks', { manual: result.mode === 'manual', target_wpm: result.targetWpm }); },
    });
  }
  document.getElementById('prepare-chunks')?.addEventListener('click', async event => {
    event.currentTarget.disabled = true;
    showMessage('Preparing reading chunks…');
    try {
      const consent = Boolean(document.getElementById('allow-ai')?.checked);
      const data = await request('chunks', { consent });
      mountReader(data.chunks);
      event.currentTarget.hidden = true;
      showMessage(`Chunks ready (${data.provider}).`);
    } catch (error) {
      event.currentTarget.disabled = false;
      showMessage(error.message, true);
    }
  });
})();
