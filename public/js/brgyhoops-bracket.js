/*
 * BrgyHoops bracket reveal (S4.9).
 *
 * Purely cosmetic: the matchups were drawn and saved on the server. This
 * script shuffles team names on screen for a moment, then reveals each
 * slot's saved value (data-final) one match at a time. It never changes
 * or submits anything. Skipped for users who prefer reduced motion.
 */
(function () {
    'use strict';

    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function reveal(board) {
        var names;

        try {
            names = JSON.parse(board.getAttribute('data-team-names') || '[]');
        } catch (e) {
            names = [];
        }

        var matches = Array.prototype.slice.call(board.querySelectorAll('[data-bracket-match]'));

        if (reduceMotion || names.length < 2 || matches.length === 0 || board.classList.contains('is-revealing')) {
            return;
        }

        board.classList.add('is-revealing');

        var slots = Array.prototype.slice.call(board.querySelectorAll('[data-bracket-slot]'));
        var timer = window.setInterval(function () {
            slots.forEach(function (slot) {
                if (!slot.classList.contains('is-revealed')) {
                    slot.textContent = names[Math.floor(Math.random() * names.length)];
                    slot.classList.add('is-shuffling');
                }
            });
        }, 80);

        var step = Math.max(60, Math.min(220, 2400 / matches.length));

        window.setTimeout(function () {
            matches.forEach(function (match, index) {
                window.setTimeout(function () {
                    match.querySelectorAll('[data-bracket-slot]').forEach(function (slot) {
                        slot.classList.remove('is-shuffling');
                        slot.classList.add('is-revealed');
                        slot.textContent = slot.getAttribute('data-final');
                    });

                    if (index === matches.length - 1) {
                        window.clearInterval(timer);
                        board.classList.remove('is-revealing');
                        window.setTimeout(function () {
                            slots.forEach(function (slot) { slot.classList.remove('is-revealed'); });
                        }, 600);
                    }
                }, index * step);
            });
        }, 900);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-bracket-board]').forEach(function (board) {
            if (board.getAttribute('data-reveal') === '1') {
                reveal(board);
            }

            var replay = board.querySelector('[data-bracket-replay]');

            if (replay) {
                replay.addEventListener('click', function () { reveal(board); });
            }
        });
    });
})();
