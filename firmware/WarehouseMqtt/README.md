# Warehouse MQTT diagnostics

Open `WarehouseMqtt.ino` in Arduino IDE and select **Arduino Portenta H7 (M7 core)**. Install Arduino_PortentaMachineControl, ArduinoJson 7 and PubSubClient. Ethernet and Wire come with the Mbed Portenta core.

Copy your local `secret.h` next to the sketch, or create one from `secret.h.example`. It must define `mqttServer` and `mqttPort`. The two credential macros in the example are optional and must be defined together. Git and Docker exclude `secret.h`.

Use the Serial Monitor at 115200 baud. The sketch subscribes to `fishnship/warehouse/order` and accepts payloads such as `{"orderId":123,"fishId":[4,4,8]}`. It simulates the sequence, logs physical inputs as observed during the test, and leaves order status untouched. The supplied fork channels 8 and 9 are recorded in the log as unmapped.
