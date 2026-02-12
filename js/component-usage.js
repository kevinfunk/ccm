(function ($, Drupal, drupalSettings, once) {
  Drupal.behaviors.ccmUsage = {
    attach: function (context, settings) {
      const elements = once('canvas-component-usage', '.canvas-usage-placeholder', context);

      if (elements.length === 0) {
        return;
      }

      const idsToCheck = [];
      const elementMap = {};

      elements.forEach((element) => {
        const componentId = element.getAttribute('data-component-id');
        idsToCheck.push(componentId);
        elementMap[componentId] = element;
      });

      const batchUrl = drupalSettings.ccm.batchUsageUrl;

      fetch(batchUrl, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
        },
        body: JSON.stringify({ components: idsToCheck })
      })
      .then(response => {
        if (!response.ok) {
          throw new Error(`Server returned ${response.status}`);
        }
        return response.json();
      })
      .then(data => {
        Object.keys(data).forEach(componentId => {
          const element = elementMap[componentId];
          const result = data[componentId];

          if (element) {
            if (result.in_use) {
              element.innerHTML = `<a href="${result.audit_url}" class="use-ajax button button--small" data-dialog-type="modal" data-dialog-options='{"width":"80%","title":"Usage Audit"}'>In use</a>`;
              Drupal.attachBehaviors(element.parentNode, settings);
            } else {
              element.textContent = 'Not in use';
            }
          }
        });
      })
      .catch(error => {
        console.error('Error checking usage batch:', error);
        idsToCheck.forEach(id => {
          if (elementMap[id]) {
            elementMap[id].innerHTML = '<span class="color-error">Error</span>';
          }
        });
      });
    }
  };
})(jQuery, Drupal, drupalSettings, once);
