// Both HTML entry points describe this installation's own API.
(() => {
    const schema = new URL('../swagger.json', document.currentScript.src);
    window.ui = SwaggerUIBundle({
        url: schema.href,
        dom_id: '#swagger-ui',
        deepLinking: true,
        validatorUrl: null,
        queryConfigEnabled: false,
        persistAuthorization: false,
        presets: [SwaggerUIBundle.presets.apis, SwaggerUIStandalonePreset],
        layout: 'StandaloneLayout',
    });
})();
