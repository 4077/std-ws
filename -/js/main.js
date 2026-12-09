// head {
var __nodeId__ = "std_ws__main";
var __nodeNs__ = "std_ws";
// }

(function (__nodeNs__, __nodeId__) {
    window[__nodeId__] = {

        sockets: {},

        self: null,

        subscribe: function (data) {
            var node = window[__nodeId__];

            node.self = data.self;

            var channel = data.channel || 'default';

            if (node.sockets[channel]) {
                return;
            }

            var scheme = location.protocol === 'https:' ? 'wss://' : 'ws://';
            var url = scheme + location.host + (data.path || '/ws')
                + '?channel=' + encodeURIComponent(channel)
                + '&self=' + encodeURIComponent(data.self || '');

            node.connect(channel, url, data.logEnabled);
        },

        connect: function (channel, url, logEnabled) {
            var node = window[__nodeId__];

            var socket = new WebSocket(url);

            node.sockets[channel] = socket;

            socket.onopen = function () {
                if (logEnabled) {
                    p('std-ws connected: ' + channel);
                }
            };

            socket.onmessage = function (event) {
                var message;

                try {
                    message = JSON.parse(event.data);
                } catch (e) {
                    return;
                }

                if ((!message.self || message.self === node.self) && message.tab !== ewma.appData.tab) {
                    ewma.trigger(message.event, message.data);
                }
            };

            socket.onclose = function () {
                delete node.sockets[channel];

                setTimeout(function () {
                    node.connect(channel, url, logEnabled);
                }, 2000);
            };

            socket.onerror = function () {
                socket.close();
            };
        }
    };
})(__nodeNs__, __nodeId__);
