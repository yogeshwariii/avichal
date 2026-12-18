/**
 * @file
 * Reloads a waiting page when the AI mentor has finished.
 */
((Drupal, once) => {
  const INTERVAL = 5000;

  Drupal.behaviors.avichalAi = {
    attach(context) {
      once('avichal-ai', '[data-avichal-ai-status]', context).forEach(
        (element) => {
          const check = async () => {
            // A page in the background can wait until the user returns.
            if (!document.hidden) {
              try {
                const response = await fetch(element.dataset.avichalAiStatus, {
                  headers: { Accept: 'application/json' },
                });
                // Any other answer, such as after logging out, also needs a
                // fresh page.
                const { status } = response.ok ? await response.json() : {};
                if (!['queued', 'running'].includes(status)) {
                  window.location.reload();
                  return;
                }
              } catch {
                // The connection was lost for a moment. Try again later.
              }
            }
            setTimeout(check, INTERVAL);
          };
          setTimeout(check, INTERVAL);
        },
      );
    },
  };
})(Drupal, once);
