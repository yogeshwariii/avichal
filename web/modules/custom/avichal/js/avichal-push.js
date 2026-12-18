/**
 * @file
 * Turns reminders on or off in this browser.
 */
((Drupal, drupalSettings, once) => {
  /**
   * Sends data to the server with Drupal's CSRF token.
   */
  async function post(url, data) {
    const token = await fetch(drupalSettings.avichalPush.tokenUrl);
    const response = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': await token.text(),
      },
      body: JSON.stringify(data),
    });
    if (!response.ok) {
      throw new Error(`Request failed with status ${response.status}`);
    }
    return response.json();
  }

  /**
   * Waits until a newly registered service worker can be used.
   */
  function whenActive(registration) {
    const worker = registration.installing || registration.waiting;
    if (registration.active || !worker) {
      return Promise.resolve();
    }
    return new Promise((resolve) => {
      worker.addEventListener('statechange', () => {
        if (worker.state === 'activated') {
          resolve();
        }
      });
    });
  }

  Drupal.behaviors.avichalPush = {
    attach(context) {
      once('avichal-push', '[data-avichal-push]', context).forEach((root) => {
        const settings = drupalSettings.avichalPush;
        const status = root.querySelector('[data-avichal-push-status]');
        const on = root.querySelector('[data-avichal-push-on]');
        const test = root.querySelector('[data-avichal-push-test]');
        const off = root.querySelector('[data-avichal-push-off]');

        const show = (isOn, message) => {
          on.hidden = isOn;
          test.hidden = !isOn;
          off.hidden = !isOn;
          status.textContent = message;
        };
        const showState = (isOn) =>
          show(
            isOn,
            isOn
              ? Drupal.t('Reminders are on in this browser.')
              : Drupal.t('Reminders are off in this browser.'),
          );

        if (
          !('serviceWorker' in navigator) ||
          !('PushManager' in window) ||
          !('Notification' in window)
        ) {
          status.textContent = Drupal.t(
            'This browser does not support reminders. On iPhone and iPad, first add this site to the Home Screen.',
          );
          return;
        }

        /**
         * Runs an action and shows a message if it fails.
         */
        const run = (button, action) => {
          button.addEventListener('click', async () => {
            button.disabled = true;
            try {
              await action();
            } catch {
              status.textContent = Drupal.t(
                'That did not work. Please try again.',
              );
            }
            button.disabled = false;
          });
        };

        const getSubscription = async () => {
          const registration = await navigator.serviceWorker.getRegistration(
            settings.worker,
          );
          return registration
            ? registration.pushManager.getSubscription()
            : null;
        };

        run(on, async () => {
          if ((await Notification.requestPermission()) !== 'granted') {
            status.textContent = Drupal.t(
              'Notifications are blocked. Allow them for this site in your browser settings.',
            );
            return;
          }
          const registration = await navigator.serviceWorker.register(
            settings.worker,
          );
          await whenActive(registration);
          const subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: settings.publicKey,
          });
          await post(settings.subscribeUrl, subscription.toJSON());
          showState(true);
        });

        run(test, async () => {
          const result = await post(settings.testUrl, {});
          status.textContent = result.ok
            ? Drupal.t('A test reminder is on its way.')
            : Drupal.t('The test reminder could not be sent.');
        });

        run(off, async () => {
          const subscription = await getSubscription();
          if (subscription) {
            await post(settings.unsubscribeUrl, {
              endpoint: subscription.endpoint,
            });
            await subscription.unsubscribe();
          }
          showState(false);
        });

        getSubscription()
          .then(async (subscription) => {
            if (subscription) {
              // Saving again keeps the server right if its copy was removed.
              await post(settings.subscribeUrl, subscription.toJSON());
            }
            showState(Boolean(subscription));
          })
          .catch(() => showState(false));
      });
    },
  };
})(Drupal, drupalSettings, once);
