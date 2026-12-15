#include <Arduino_PortentaMachineControl.h>
#include <ArduinoJson.h>
#include <Ethernet.h>
#include <PubSubClient.h>
#include <Wire.h>

#if __has_include("secret.h")
#include "secret.h"
#else
const char* mqttServer = "138.199.155.78";
const int mqttPort = 1883;
#endif

#if defined(FISHNSHIP_MQTT_USERNAME) != defined(FISHNSHIP_MQTT_PASSWORD)
#error Define both MQTT credential macros in secret.h.
#endif

constexpr char orderTopic[] = "fishnship/warehouse/order";
constexpr char commandTopic[] = "fishnship/warehouse/diagnostics/command";
constexpr char replyTopic[] = "fishnship/warehouse/diagnostics/reply";
constexpr char presenceTopic[] = "fishnship/warehouse/diagnostics/presence";
constexpr unsigned long reconnectInterval = 5000;
constexpr unsigned long heartbeatInterval = 15000;
constexpr unsigned int maxFishCount = 100;

EthernetClient ethernetClient;
PubSubClient mqttClient(ethernetClient);
char clientId[40];
unsigned long lastConnectAttempt;
unsigned long lastHeartbeat;
bool ethernetReady = false;
bool hasOrder = false;
bool busy = false;
bool cancelSimulation = false;
char simulationCommandId[33] = {};
char lastCommandId[33] = {};
int orderId;
unsigned int fishCount;

struct MotionStep {
  const char* name;
  uint8_t output;
  unsigned long durationMs;
  const char* inputName;
  int inputPin;
};

const MotionStep moveToConveyor[] = {
  {"Horizontal forward", 2, 2500},
  {"Vertical down", 6, 1200},
  {"Fork extend", 8, 3000, "DI5 fork front", DIN_READ_CH_PIN_05},
  {"Vertical up", 7, 500},
  {"Fork retract", 9, 1000},
  {"Horizontal back", 3, 2000},
  {"Vertical down", 6, 1500},
};

const MotionStep returnToStorage[] = {
  {"Vertical up", 7, 1500},
  {"Horizontal forward", 2, 2000},
  {"Fork extend", 8, 1000},
  {"Vertical down", 6, 500},
  {"Fork retract", 9, 3000, "DI6 fork home", DIN_READ_CH_PIN_06},
  {"Vertical up", 7, 1200, "DI4 vertical track", DIN_READ_CH_PIN_04},
  {"Horizontal back", 3, 2500, "DI0 horizontal home", DIN_READ_CH_PIN_00},
};

bool simulateStep(const MotionStep& step);

void logPrefix(const char* component) {
  Serial.print('[');
  Serial.print(millis());
  Serial.print(" ms] [");
  Serial.print(component);
  Serial.print("] ");
}

void replyToCommand(const char* id, const char* status) {
  char payload[96];
  snprintf(payload, sizeof(payload), "{\"id\":\"%s\",\"status\":\"%s\"}", id, status);
  const bool sent = mqttClient.publish(replyTopic, payload);
  logPrefix("COMMAND");
  Serial.print(status);
  Serial.println(sent ? " | reply sent" : " | could not send reply");
}

void handleCommand(byte* payload, unsigned int length) {
  JsonDocument command;
  if (length > 256 || deserializeJson(command, payload, length)) return;

  const char* id = command["id"] | "";
  const char* action = command["action"] | "";
  if (strlen(id) != 32 || strspn(id, "0123456789abcdef") != 32 || strcmp(id, lastCommandId) == 0) return;
  strcpy(lastCommandId, id);

  if (strcmp(action, "status") == 0) {
    replyToCommand(id, busy || hasOrder ? "busy" : "ready");
  } else if (strcmp(action, "cancel") == 0) {
    cancelSimulation = busy || hasOrder;
    replyToCommand(id, cancelSimulation ? "cancelling" : "idle");
  } else if (strcmp(action, "simulate") == 0) {
    if (busy || hasOrder) {
      replyToCommand(id, "busy");
      return;
    }

    const int count = command["fishCount"] | 0;
    if (count < 1 || count > 10) return;

    strcpy(simulationCommandId, id);
    orderId = 0;
    fishCount = count;
    hasOrder = true;
    replyToCommand(id, "accepted");
  }
}

void onMessage(char* topic, byte* payload, unsigned int length) {
  if (strcmp(topic, commandTopic) == 0) {
    handleCommand(payload, length);
    return;
  }
  if (strcmp(topic, orderTopic) != 0) return;

  logPrefix("MQTT");
  Serial.print("Order payload bytes: ");
  Serial.println(length);

  if (busy || hasOrder) {
    logPrefix("ORDER");
    Serial.println("Ignored: a test order is already queued or running.");
    return;
  }

  JsonDocument order;
  DeserializationError error = deserializeJson(order, payload, length);
  if (error) {
    logPrefix("JSON");
    Serial.print("Rejected: ");
    Serial.println(error.c_str());
    return;
  }

  const JsonArrayConst fish = order["fishId"].as<JsonArrayConst>();
  if (!order["orderId"].is<int>() || order["orderId"].as<int>() <= 0 ||
      fish.isNull() || fish.size() == 0 || fish.size() > maxFishCount) {
    logPrefix("JSON");
    Serial.println("Rejected: expected a positive orderId and 1-100 fishId entries.");
    return;
  }

  orderId = order["orderId"].as<int>();
  fishCount = fish.size();
  hasOrder = true;
}

void connectMqtt() {
  lastConnectAttempt = millis();
  logPrefix("MQTT");
  Serial.println("Connecting to broker...");

#ifdef FISHNSHIP_MQTT_USERNAME
  const bool connected = mqttClient.connect(clientId, FISHNSHIP_MQTT_USERNAME, FISHNSHIP_MQTT_PASSWORD,
                                             presenceTopic, 0, true, "offline");
#else
  const bool connected = mqttClient.connect(clientId, presenceTopic, 0, true, "offline");
#endif

  if (!connected) {
    logPrefix("MQTT");
    Serial.print("Connect failed. PubSubClient state: ");
    Serial.println(mqttClient.state());
    return;
  }

  logPrefix("MQTT");
  if (mqttClient.subscribe(orderTopic) && mqttClient.subscribe(commandTopic, 1)) {
    Serial.println("Subscribed to warehouse orders and diagnostics commands.");
    if (!mqttClient.publish(presenceTopic, "online", true)) {
      logPrefix("MQTT");
      Serial.println("Could not publish online status.");
    }
  } else {
    Serial.println("Subscribe failed. Reconnecting on the next attempt.");
    mqttClient.disconnect();
  }
}

bool waitWhilePollingMqtt(unsigned long durationMs) {
  const unsigned long started = millis();
  while (millis() - started < durationMs) {
    if (!mqttClient.loop() || cancelSimulation) return false;
    delay(10);
  }
  return true;
}

bool simulateStep(const MotionStep& step) {
  logPrefix("MOTION");
  Serial.print(step.name);
  Serial.print(" | requested DO");
  Serial.print(step.output);
  Serial.print(" | duration ");
  Serial.print(step.durationMs);
  Serial.println(step.output > 7 ? " ms | unmapped output | simulated" : " ms | simulated");

  if (!waitWhilePollingMqtt(step.durationMs)) return false;
  if (step.inputName) {
    logPrefix("INPUT");
    Serial.print(step.inputName);
    Serial.print(" at end of simulated step: ");
    Serial.println(MachineControl_DigitalInputs.read(step.inputPin) ? "HIGH" : "LOW");
  }
  return true;
}

bool runSimulation() {
  if (cancelSimulation) return false;
  for (const MotionStep& step : moveToConveyor) {
    if (!simulateStep(step)) return false;
  }

  if (MachineControl_DigitalInputs.read(DIN_READ_CH_PIN_01)) {
    if (!simulateStep({"Conveyor forward (DI1 high)", 0, 1000})) return false;
  } else {
    logPrefix("INPUT");
    Serial.println("DI1 low. Conveyor forward skipped.");
  }

  for (unsigned int fish = 0; fish < fishCount; fish++) {
    logPrefix("DISPENSE");
    Serial.print("Simulated fish ");
    Serial.print(fish + 1);
    Serial.print('/');
    Serial.println(fishCount);
    if (!waitWhilePollingMqtt(1000)) return false;
  }

  if (MachineControl_DigitalInputs.read(DIN_READ_CH_PIN_02)) {
    if (!simulateStep({"Conveyor reverse (DI2 high)", 1, 1000})) return false;
  } else {
    logPrefix("INPUT");
    Serial.println("DI2 low. Conveyor reverse skipped.");
  }

  for (const MotionStep& step : returnToStorage) {
    if (!simulateStep(step)) return false;
  }
  return true;
}

void simulateOrder() {
  hasOrder = false;
  busy = true;
  logPrefix("ORDER");
  Serial.print("Starting simulation | order ");
  Serial.print(orderId);
  Serial.print(" | fish count ");
  Serial.println(fishCount);

  const bool completed = runSimulation();
  if (simulationCommandId[0]) {
    replyToCommand(simulationCommandId, completed ? "simulated" : "cancelled");
    simulationCommandId[0] = '\0';
  }
  logPrefix("ORDER");
  Serial.println(completed ? "Simulation complete." : "Simulation stopped.");
  cancelSimulation = false;
  busy = false;
}

void setup() {
  Serial.begin(115200);
  const unsigned long serialStart = millis();
  while (!Serial && millis() - serialStart < 2000) delay(10);

  logPrefix("BOOT");
  Serial.println("FishNShip MQTT diagnostics. Motion disabled.");

  Wire.begin();
  MachineControl_DigitalInputs.begin();
  logPrefix("INPUT");
  Serial.println("I2C and digital inputs initialized.");

  if (mqttServer[0] == '\0') {
    logPrefix("CONFIG");
    Serial.println("Local secret.h is missing or mqttServer is empty.");
    return;
  }

  logPrefix("ETHERNET");
  Serial.println("Requesting a DHCP address...");
  if (Ethernet.begin() == 0) {
    logPrefix("ETHERNET");
    Serial.println("DHCP failed. Check cable and DHCP, then reset.");
    return;
  }

  const IPAddress ip = Ethernet.localIP();
  logPrefix("ETHERNET");
  Serial.print("Address assigned: ");
  Serial.println(ip);

  // Use a diagnostic ID so this connection does not replace the live controller.
  snprintf(clientId, sizeof(clientId), "fishnship-diag-%u-%u-%u-%u", ip[0], ip[1], ip[2], ip[3]);
  mqttClient.setServer(mqttServer, mqttPort);
  mqttClient.setCallback(onMessage);
  mqttClient.setSocketTimeout(3);
  if (!mqttClient.setBufferSize(2048)) {
    logPrefix("MQTT");
    Serial.println("Could not allocate the MQTT packet buffer.");
    return;
  }

  ethernetReady = true;
  connectMqtt();
}

void loop() {
  if (ethernetReady) {
    if (mqttClient.connected()) {
      mqttClient.loop();
    } else if (millis() - lastConnectAttempt >= reconnectInterval) {
      connectMqtt();
    }
    if (hasOrder) simulateOrder();
  }

  if (millis() - lastHeartbeat >= heartbeatInterval) {
    lastHeartbeat = millis();
    logPrefix("HEARTBEAT");
    Serial.print("Simulation mode | Ethernet ");
    Serial.print(ethernetReady ? "ready" : "not ready");
    Serial.print(" | MQTT ");
    Serial.println(mqttClient.connected() ? "connected" : "disconnected");
  }
}
