(() => {
  const form = document.getElementById('text-form');
  if (!form) return;
  const questionList = document.getElementById('question-list');
  const vocabList = document.getElementById('vocab-list');
  const quiz = JSON.parse(form.dataset.quiz || '[]');
  const vocab = JSON.parse(form.dataset.vocab || '[]');
  function field(label, value = '', type = 'text') {
    const wrap = document.createElement('label');
    wrap.className = 'fbv2-field';
    wrap.textContent = label;
    const input = document.createElement('input');
    input.type = type;
    input.value = value;
    wrap.append(input);
    return [wrap, input];
  }
  function addQuestion(data = {}) {
    if (!questionList) return;
    const box = document.createElement('div');
    box.className = 'fbv2-activity question-editor';
    const [qLabel, qInput] = field('Question', data.question || '');
    qInput.required = true;
    const typeLabel = document.createElement('label');
    typeLabel.className = 'fbv2-field';
    typeLabel.textContent = 'Type';
    const type = document.createElement('select');
    for (const [value, label] of [['multiple', 'Multiple choice'], ['boolean', 'True or false']]) {
      const option = new Option(label, value);
      type.add(option);
    }
    type.value = (data.options || []).length === 2 && (data.options || []).includes('True') ? 'boolean' : 'multiple';
    typeLabel.append(type);
    const options = document.createElement('div');
    const optionInputs = [];
    for (let i = 0; i < 4; i++) {
      const [label, input] = field(`Answer ${i + 1}`, data.options?.[i] || '');
      optionInputs.push(input);
      options.append(label);
    }
    const correctLabel = document.createElement('label');
    correctLabel.className = 'fbv2-field';
    correctLabel.textContent = 'Correct answer';
    const correct = document.createElement('select');
    for (let i = 0; i < 4; i++) correct.add(new Option(`Answer ${i + 1}`, String(i)));
    correct.value = String(data.correct_index || 0);
    correctLabel.append(correct);
    const remove = document.createElement('button');
    remove.type = 'button'; remove.className = 'btn-outline-byu'; remove.textContent = 'Remove question';
    remove.addEventListener('click', () => box.remove());
    const syncType = () => {
      const bool = type.value === 'boolean';
      if (bool) { optionInputs[0].value = 'True'; optionInputs[1].value = 'False'; }
      optionInputs.forEach((input, i) => { input.parentElement.hidden = bool && i > 1; });
      [...correct.options].forEach((option, i) => { option.hidden = bool && i > 1; });
      if (bool && Number(correct.value) > 1) correct.value = '0';
    };
    type.addEventListener('change', syncType);
    box.append(qLabel, typeLabel, options, correctLabel, remove);
    questionList.append(box);
    box.fbv2Read = () => ({ question: qInput.value.trim(), options: optionInputs.slice(0, type.value === 'boolean' ? 2 : 4).map(input => input.value.trim()).filter(Boolean), correct_index: Number(correct.value) });
    syncType();
  }
  function addVocab(data = {}) {
    if (!vocabList) return;
    const box = document.createElement('div');
    box.className = 'fbv2-activity vocab-editor';
    const [wordLabel, word] = field('Word', data.word || '');
    const [definitionLabel, definition] = field('Definition', data.definition || '');
    const [exampleLabel, example] = field('Example (optional)', data.example || '');
    const remove = document.createElement('button');
    remove.type = 'button'; remove.className = 'btn-outline-byu'; remove.textContent = 'Remove word';
    remove.addEventListener('click', () => box.remove());
    box.append(wordLabel, definitionLabel, exampleLabel, remove);
    box.fbv2Read = () => ({ word: word.value.trim(), definition: definition.value.trim(), example: example.value.trim() });
    vocabList.append(box);
  }
  quiz.forEach(addQuestion); vocab.forEach(addVocab);
  document.getElementById('add-question')?.addEventListener('click', () => addQuestion());
  document.getElementById('add-vocab')?.addEventListener('click', () => addVocab());
  form.addEventListener('submit', event => {
    const questions = [...document.querySelectorAll('.question-editor')].map(el => el.fbv2Read());
    const words = [...document.querySelectorAll('.vocab-editor')].map(el => el.fbv2Read()).filter(v => v.word || v.definition);
    if (questions.some(q => !q.question || q.options.length < 2 || q.correct_index >= q.options.length)) {
      event.preventDefault(); alert('Each question needs a question, at least two answers, and a valid correct answer.'); return;
    }
    if (words.some(v => !v.word || !v.definition)) {
      event.preventDefault(); alert('Each vocabulary item needs a word and definition.'); return;
    }
    document.getElementById('quiz-json').value = JSON.stringify(questions);
    document.getElementById('vocab-json').value = JSON.stringify(words);
  });
  const chunkEditor = document.getElementById('chunk-editor');
  if (!chunkEditor) return;
  const status = document.getElementById('chunk-status');
  const lines = document.getElementById('chunk-lines');
  async function call(action, extra = {}) {
    const response = await fetch(`${window.FBV2_CONFIG.baseUrl}/api.php`, {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.FBV2_CONFIG.csrf },
      body: JSON.stringify({ action, version_id: Number(chunkEditor.dataset.versionId), ...extra })
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || 'Request failed');
    return data;
  }
  document.getElementById('generate-chunks').addEventListener('click', async () => {
    if (!document.getElementById('chunk-consent').checked) { status.textContent = 'Please acknowledge the AI text notice first.'; return; }
    status.textContent = 'Preparing chunks…';
    try { const data = await call('chunks', { consent: true, regenerate: true }); lines.value = data.chunks.join('\n'); status.textContent = `Chunks ready (${data.provider}). Review them before assigning.`; }
    catch (error) { status.textContent = error.message; }
  });
  document.getElementById('save-chunks').addEventListener('click', async () => {
    status.textContent = 'Saving boundaries…';
    try {
      const oldVersion = Number(chunkEditor.dataset.versionId);
      const data = await call('save_chunks', { chunks: lines.value.split(/\r?\n/).map(s => s.trim()).filter(Boolean) });
      status.textContent = data.version_id !== oldVersion ? 'Saved as a new passage version. Reloading…' : 'Chunk boundaries saved.';
      if (data.version_id !== oldVersion) window.location.reload();
    }
    catch (error) { status.textContent = error.message; }
  });
})();
