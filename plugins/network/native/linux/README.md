# Linux network status

Requires NetworkManager and `nmcli`. Reports managed connected devices, known transport types, NetworkManager's cached connectivity result, and metering (`null` if unknown). A full connectivity result counts as validated; no endpoint probe is initiated by the plugin. Systems without NetworkManager reject the request.
