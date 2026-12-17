(() => {
    'use strict';

    function wordCount(value) {
        return (String(value).trim().match(/\S+/gu) || []).length;
    }

    /** Mount one chunk reader. Chunks must be an ordered, exact partition of the passage. */
    function mount(container, options = {}) {
        if (!(container instanceof HTMLElement)) {
            throw new TypeError('Reader container is required.');
        }
        const chunks = Array.isArray(options.chunks) ? options.chunks.map(String) : [];
        const original = options.text == null ? null : String(options.text);
        if (original !== null && chunks.join('') !== original) {
            throw new Error('Reader chunks do not match the passage.');
        }

        container.classList.add('fbv2-reader');
        container.tabIndex = 0;
        container.innerHTML = `
            <div class="fbv2-reader-toolbar">
                <label>Mode <select data-reader-mode><option value="auto">Automatic</option><option value="manual">Manual advance</option></select></label>
                <label>Target pace <input data-reader-wpm type="number" min="50" max="1000" step="10" value="250"> WPM</label>
            </div>
            <div class="fbv2-reader-stage" data-reader-stage aria-live="off"></div>
            <p class="fbv2-reader-progress" data-reader-progress aria-live="off"></p>
            <div class="fbv2-reader-actions">
                <button type="button" class="btn-byu" data-reader-play>Play</button>
                <button type="button" class="btn-outline-byu" data-reader-back>Back</button>
                <button type="button" class="btn-outline-byu" data-reader-next>Next</button>
                <button type="button" class="btn-outline-byu" data-reader-restart>Restart</button>
            </div>
            <p class="fbv2-reader-hint">Space plays or pauses. Left and right arrows move between chunks. Home restarts.</p>
            <p class="fbv2-reader-status" data-reader-status role="status" aria-live="polite"></p>
        `;
        const mode = container.querySelector('[data-reader-mode]');
        const wpm = container.querySelector('[data-reader-wpm]');
        const stage = container.querySelector('[data-reader-stage]');
        const progress = container.querySelector('[data-reader-progress]');
        const play = container.querySelector('[data-reader-play]');
        const back = container.querySelector('[data-reader-back]');
        const next = container.querySelector('[data-reader-next]');
        const restart = container.querySelector('[data-reader-restart]');
        const status = container.querySelector('[data-reader-status]');
        let index = 0;
        let playing = false;
        let completed = false;
        let timer = 0;
        let startedAt = 0;
        let remaining = 0;

        function currentWpm() {
            const numeric = Number.parseInt(wpm.value, 10);
            const pace = Number.isFinite(numeric) ? Math.min(1000, Math.max(50, numeric)) : 250;
            wpm.value = String(pace);
            return pace;
        }

        function duration() {
            if (index >= chunks.length) return 0;
            return Math.max(450, Math.round((Math.max(1, wordCount(chunks[index])) / currentWpm()) * 60000));
        }

        function stopTimer() {
            if (timer) window.clearTimeout(timer);
            timer = 0;
        }

        function pause() {
            if (!playing) return;
            if (mode.value === 'auto' && startedAt) {
                remaining = Math.max(0, remaining - (performance.now() - startedAt));
            }
            stopTimer();
            playing = false;
            play.textContent = 'Play';
            status.textContent = 'Paused.';
        }

        function render() {
            stage.textContent = index < chunks.length ? chunks[index].trim() : 'Finished';
            progress.textContent = chunks.length ? `Chunk ${Math.min(index + 1, chunks.length)} of ${chunks.length}` : 'No text to read';
            back.disabled = index <= 0;
            next.disabled = index >= chunks.length;
            play.disabled = chunks.length === 0 || index >= chunks.length;
            wpm.disabled = mode.value === 'manual';
            play.textContent = mode.value === 'manual' ? 'Next' : (playing ? 'Pause' : 'Play');
        }

        function finish() {
            stopTimer();
            playing = false;
            index = chunks.length;
            remaining = 0;
            render();
            status.textContent = 'Reading complete.';
            if (!completed) {
                completed = true;
                if (typeof options.onComplete === 'function') {
                    options.onComplete({ mode: mode.value, targetWpm: mode.value === 'auto' ? currentWpm() : null, chunkCount: chunks.length });
                }
            }
        }

        function schedule() {
            if (!playing || mode.value !== 'auto') return;
            stopTimer();
            if (!remaining) remaining = duration();
            startedAt = performance.now();
            timer = window.setTimeout(() => {
                timer = 0;
                remaining = 0;
                if (index + 1 >= chunks.length) finish();
                else {
                    index += 1;
                    render();
                    schedule();
                }
            }, remaining);
        }

        function goNext() {
            if (index >= chunks.length) return;
            stopTimer();
            remaining = 0;
            if (index + 1 >= chunks.length) finish();
            else {
                index += 1;
                render();
                schedule();
            }
        }

        function goBack() {
            if (index <= 0) return;
            stopTimer();
            remaining = 0;
            index -= 1;
            render();
            schedule();
        }

        function reset() {
            stopTimer();
            playing = false;
            completed = false;
            index = 0;
            remaining = 0;
            startedAt = 0;
            status.textContent = '';
            render();
        }

        function togglePlay() {
            if (mode.value === 'manual') {
                goNext();
                return;
            }
            if (playing) {
                pause();
            } else if (index < chunks.length) {
                playing = true;
                status.textContent = '';
                render();
                schedule();
            }
        }

        function onKeydown(event) {
            if (event.target instanceof HTMLElement && event.target.closest('input, select, button, textarea, a')) return;
            if (event.key === ' ' || event.key === 'Spacebar') {
                event.preventDefault();
                togglePlay();
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                goNext();
            } else if (event.key === 'ArrowLeft') {
                event.preventDefault();
                goBack();
            } else if (event.key === 'Home') {
                event.preventDefault();
                reset();
            }
        }

        play.addEventListener('click', togglePlay);
        back.addEventListener('click', goBack);
        next.addEventListener('click', goNext);
        restart.addEventListener('click', reset);
        mode.addEventListener('change', reset);
        wpm.addEventListener('change', () => {
            currentWpm();
            if (playing) {
                remaining = 0;
                schedule();
            }
        });
        container.addEventListener('keydown', onKeydown);
        render();
        return {
            reset,
            destroy() {
                stopTimer();
                container.removeEventListener('keydown', onKeydown);
                container.replaceChildren();
                container.classList.remove('fbv2-reader');
            },
            getState() {
                return { index, playing, completed, mode: mode.value, targetWpm: currentWpm() };
            },
        };
    }

    window.FBV2Reader = { mount };
})();
