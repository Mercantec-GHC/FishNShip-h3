#include <Arduino.h>
#include <ArduinoJson.h>
#include <Arduino_PortentaMachineControl.h>
#include <Ethernet.h>
#include <PubSubClient.h>

#include <secret.h>
#include <MachineMapping.h>

#include "WarehouseMapping.h"

namespace
{
  const char *orderTopic = "fishnship/warehouse/order";
  const char *statusTopic = "fishnship/warehouse/status";

  EthernetClient ethernetClient;
  PubSubClient mqttClient(ethernetClient);

  bool newOrderReceived = false;
  String orderMessage = "";
  int orderId = 0;
  int fishCount = 0;

  void callback(char *topic, byte *payload, unsigned int length)
  {
    orderMessage = "";

    Serial.print("Message received on topic: ");
    Serial.println(topic);

    for (unsigned int i = 0; i < length; i++)
    {
      orderMessage += static_cast<char>(payload[i]);
    }

    Serial.print("Message: ");
    Serial.println(orderMessage);

    if (String(topic) == orderTopic)
    {
      Serial.println("New order received");
      newOrderReceived = true;
    }
  }

  void readJson(const String &jsonPayload)
  {
    StaticJsonDocument<200> doc;

    DeserializationError error = deserializeJson(doc, jsonPayload);
    if (error)
    {
      Serial.println("JSON parse failed");
      return;
    }

    orderId = doc["orderId"];
    JsonArray fishFromPayload = doc["fishId"];
    fishCount = fishFromPayload.size();

    Serial.print("Order ID: ");
    Serial.println(orderId);

    Serial.print("Fish count: ");
    Serial.println(fishCount);
  }
} // namespace

void warehouseSetup()
{
  Serial.begin(115200);

  MachineControl_DigitalOutputs.begin();
  MachineControl_DigitalInputs.begin();

  while (!Serial)
  {
    delay(10);
  }

  Serial.println("Connecting to Ethernet...");
  if (Ethernet.begin() == 0)
  {
    Serial.println("Ethernet connection failed!");
    return;
  }

  Serial.print("Ethernet connected. IP: ");
  Serial.println(Ethernet.localIP());

  mqttClient.setServer(mqttServer, mqttPort);
  mqttClient.setCallback(callback);
  if (mqttClient.connect("fishnship-warehouse",
                         NULL,
                         NULL,
                         "fishnship/warehouse",
                         0,
                         true,
                         "offline"))
  {
    mqttClient.subscribe(orderTopic);
  }
}

void warehouseLoop()
{
  mqttClient.loop();

  if (newOrderReceived)
  {
    newOrderReceived = false;

    readJson(orderMessage);

    String processingMessage = "{\"orderId\":" + String(orderId) + ",\"fishId\":" + String(fishCount) + ",\"status\":\"processing\"}";
    mqttClient.publish(statusTopic, processingMessage.c_str());

    Serial.print("Published: ");
    Serial.println(processingMessage);
    Serial.println("Processing order...");
    Serial.println(orderMessage);

    moveBoxToConveyorBelt();
    dispenseFish(fishCount);
    returnBoxToStorage();

    String completedMessage = "{\"orderId\":" + String(orderId) + ",\"fishId\":" + String(fishCount) + ",\"status\":\"completed\"}";
    mqttClient.publish(statusTopic, completedMessage.c_str());
    Serial.print("Published: ");
    Serial.println(completedMessage);
    Serial.println("order completed!");
  }
}
