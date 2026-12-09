# Warehouse MQTT diagnostics

Open `WarehouseMqtt.ino` in Arduino IDE and select **Arduino Portenta H7 (M7 core)**. Install Arduino_PortentaMachineControl, ArduinoJson 7 and PubSubClient. Ethernet and Wire come with the Mbed Portenta core.

The sketch defaults to `138.199.155.78:1883`. To override it or configure broker credentials, copy your local `secret.h` next to the sketch or create one from `secret.h.example`. The two credential macros must be defined together. Git and Docker exclude `secret.h`.

Use the Serial Monitor at 115200 baud. The sketch subscribes to `fishnship/warehouse/order` and accepts payloads such as `{"orderId":123,"fishId":[4,4,8]}`. It simulates the sequence, logs physical inputs as observed during the test, and leaves order status untouched. The supplied fork channels 8 and 9 are recorded in the log as unmapped.

Use **Warehouse MQTT** on the local site or pair the hosted site with the local tool under **Code and upload**. The browser can request controller status, simulate a test order with 1–10 fish, or cancel the simulation. These commands use the dedicated diagnostics topic. Replies appear in the MQTT activity list, and test orders leave the physical outputs off.
