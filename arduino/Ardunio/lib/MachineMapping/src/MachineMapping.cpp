#include <Arduino.h>
#include <Arduino_PortentaMachineControl.h>
#include "MachineMapping.h"

void moveBoxToConveyorBelt()
{
  Serial.println("Moving box to conveyor belt...");
  // Everything starts from 0.0

  // Horizontal forward
  MachineControl_DigitalOutputs.write(2, HIGH);
  delay(2500); // 2,5 sec
  MachineControl_DigitalOutputs.write(2, LOW);

  // Vertical down
  MachineControl_DigitalOutputs.write(6, HIGH);
  delay(1200); // 1,2 sec
  MachineControl_DigitalOutputs.write(6, LOW);

  // Cantilever front
  MachineControl_DigitalOutputs.write(8, HIGH);
  delay(3000); // 3 sec
  if (MachineControl_DigitalInputs.read(DIN_READ_CH_PIN_05))
  {
    Serial.println("CH05: Cantilever front switch reached");
  }
  MachineControl_DigitalOutputs.write(8, LOW);

  // Vertical up
  MachineControl_DigitalOutputs.write(7, HIGH);
  delay(500); // 5 millisec?
  MachineControl_DigitalOutputs.write(7, LOW);

  // Cantilever back
  MachineControl_DigitalOutputs.write(9, HIGH);
  delay(1000); // 1 sec
  MachineControl_DigitalOutputs.write(9, LOW);

  // Horizontal back
  MachineControl_DigitalOutputs.write(3, HIGH);
  delay(2000); // 2 sec
  MachineControl_DigitalOutputs.write(3, LOW);

  // Vertical down
  MachineControl_DigitalOutputs.write(6, HIGH);
  delay(1500); // 1,5 sec
  MachineControl_DigitalOutputs.write(6, LOW);
}

void returnBoxToStorage()
{
  Serial.println("Returning box to storage");

  // Vertical up
  MachineControl_DigitalOutputs.write(7, HIGH);
  delay(1500); // 1,5 sec
  MachineControl_DigitalOutputs.write(7, LOW);

  // Horizontal forward
  MachineControl_DigitalOutputs.write(2, HIGH);
  delay(2000); // 2 sec
  MachineControl_DigitalOutputs.write(2, LOW);

  // Cantilever front
  MachineControl_DigitalOutputs.write(8, HIGH);
  delay(1000); // 1 sec
  MachineControl_DigitalOutputs.write(8, LOW);

  // Vertical down
  MachineControl_DigitalOutputs.write(6, HIGH);
  delay(500); // 5 millisec
  MachineControl_DigitalOutputs.write(6, LOW);

  // Cantilever back
  MachineControl_DigitalOutputs.write(9, HIGH);
  delay(3000); // 3 sec
  if (MachineControl_DigitalInputs.read(DIN_READ_CH_PIN_06))
  {
    Serial.println("CH06: Cantilever home switch reached");
  }
  MachineControl_DigitalOutputs.write(9, LOW);

  // Vertical up
  MachineControl_DigitalOutputs.write(7, HIGH);
  delay(1200); // 1,2 sec
  if (MachineControl_DigitalInputs.read(DIN_READ_CH_PIN_04))
  {
    Serial.println("CH04: Vertical tack switch reached");
  }
  MachineControl_DigitalOutputs.write(7, LOW);

  // Horizontal back
  MachineControl_DigitalOutputs.write(3, HIGH);
  delay(2500); // 2,5 sec
  if (MachineControl_DigitalInputs.read(DIN_READ_CH_PIN_00))
  {
    Serial.println("CH00: Horizontal rack home switcg reached");
  }
  MachineControl_DigitalOutputs.write(3, LOW);
}

void dispenseFish()
{
  JsonArray fishFromPayload = doc["fishId"];
  int fishCount = 0;
  fishCount = fishFromPayload.size();
  
  Serial.print("Fish count: ");
  Serial.println(fishCount);

  // Light barrier inside inactive - Move conveyor belt forward
  if (MachineControl_DigitalInputs.read(DIN_READ_CH_PIN_01,) == false)
  {
    Serial.println("CH01: Moving conveyor belt forward");
    MachineControl_DigitalOutputs.write(0, HIGH);
    delay(1000); // 1 sec
    MachineControl_DigitalOutputs.write(0, LOW);
  }

  // Iterate through the number of fish to dispense
  for(int fishId : fishFromPayload){
    Serial.print("Dispensing fish ");
    Serial.println(fishId);
    delay(1000);
    
    String completedMessage = "{\"orderId\":" + String(orderId) + ",\"fishId\":" + String(fishId) + ",\"status\":\"completed\"}";
    mqttClient.publish(statusTopic, completedMessage.c_str());

    Serial.print("Published: ");
    Serial.println(completedMessage);
  }

  // Light barrier outside inactive - move conveyor belt back
  if (MachineControl_DigitalInputs.read(DIN_READ_CH_PIN_02) == false)
  {
    Serial.println("CH02: Moving conveyor belt forward");
    MachineControl_DigitalOutputs.write(1, HIGH);
    delay(1000); // 1 sec
    MachineControl_DigitalOutputs.write(1, LOW);
  }
}
