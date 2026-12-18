/**
 * @file
 * Shows the time of a running focus session.
 *
 * The server stores the start time. This script only counts on from the
 * elapsed seconds in the page, so reloading or closing it loses nothing.
 */
((Drupal, once) => {
  Drupal.behaviors.avichalTimer = {
    attach(context) {
      once('avichal-timer', '[data-avichal-timer]', context).forEach(
        (timer) => {
          const elapsedAtLoad = Number(timer.dataset.elapsed);
          const planned = Number(timer.dataset.planned) * 60;
          const loaded = performance.now();
          const time = timer.querySelector('[data-avichal-time]');
          const done = timer.querySelector('[data-avichal-done]');

          const update = () => {
            const seconds =
              elapsedAtLoad + Math.floor((performance.now() - loaded) / 1000);
            const rest = String(seconds % 60).padStart(2, '0');
            time.textContent = `${Math.floor(seconds / 60)}:${rest}`;
            if (seconds >= planned && !done.textContent) {
              done.textContent = Drupal.t(
                'Your focus time is complete. Take a short break or finish the task.',
              );
            }
          };
          update();
          setInterval(update, 1000);
        },
      );
    },
  };

  // The browser may show an old copy of the page after "Back".
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
      window.location.reload();
    }
  });
})(Drupal, once);
