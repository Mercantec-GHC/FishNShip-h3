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

  StaticJsonDocument<200> doc;
  bool newOrderReceived = false;
  String orderMessage = "";
  int orderId = 0;

  void callback(char *topic, byte *payload, unsigned int length)
  {
    orderMessage = "";

    Serial.print("Message received on topic: ");
    Serial.println(topic);

    for (int i = 0; i < length; i++)
    {
      orderMessage += (char)payload[i];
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
    DeserializationError error = deserializeJson(doc, jsonPayload);
    if (error)
    {
      Serial.println("JSON parse failed");
      return;
    }

    orderId = doc["orderId"];
    Serial.print("Order ID: ");
    Serial.println(orderId);
  }
}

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
  if (mqttClient.connect("fishnship-warehouse", // Client ID
                         NULL,                  // Username
                         NULL,                  // Password
                         "fishnship/warehouse", // Last Will - If the arduino crashes, the broker will send a message to this topic
                         0,                     // QoS - Only send once
                         true,                  // retain - Saves the lates value to broker
                         "offline"))            // Last Will Message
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

    String processingMessage = "{\"orderId\":" + String(orderId) + ",\"status\":\"processing\"}";

    mqttClient.publish(statusTopic, processingMessage.c_str());
    Serial.print("Published: ");
    Serial.println(processingMessage);
    Serial.println("Processing order...");
    Serial.println(orderMessage);

    moveBoxToConveyorBelt();
    dispenseFish();
    returnBoxToStorage();

    Serial.println("order completed!");
  }
}
