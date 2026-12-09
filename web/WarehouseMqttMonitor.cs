using System.Text.Json;
using MQTTnet;
using MQTTnet.Formatter;
using MQTTnet.Protocol;

internal sealed class WarehouseMqttMonitor(IConfiguration configuration, ILogger<WarehouseMqttMonitor> logger)
    : BackgroundService
{
    private const string OrderTopic = "fishnship/warehouse/order";
    private const string StatusTopic = "fishnship/warehouse/status";
    private const string ControllerTopic = "fishnship/warehouse";
    private const string CommandTopic = "fishnship/warehouse/diagnostics/command";
    private const string ReplyTopic = "fishnship/warehouse/diagnostics/reply";
    private const string PresenceTopic = "fishnship/warehouse/diagnostics/presence";
    private const int HistoryLimit = 25;

    private readonly object gate = new();
    private readonly Queue<WarehouseEvent> events = new();
    private string connection = "disabled";
    private WarehouseEvent? controller;
    private IMqttClient? publisher;

    public WarehouseSnapshot GetSnapshot()
    {
        lock (gate)
            return new(connection, controller, events.Reverse().ToArray());
    }

    public async Task<bool> PublishCommand(string id, WarehouseCommand command, CancellationToken cancellationToken)
    {
        IMqttClient? client;
        lock (gate) client = publisher;
        if (client is null || !client.IsConnected)
            return false;

        var payload = JsonSerializer.Serialize(new { id, action = command.Action, fishCount = command.FishCount });
        var message = new MqttApplicationMessageBuilder()
            .WithTopic(CommandTopic)
            .WithPayload(payload)
            .WithQualityOfServiceLevel(MqttQualityOfServiceLevel.AtLeastOnce)
            .Build();
        using var timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        timeout.CancelAfter(TimeSpan.FromSeconds(4));
        try { return (await client.PublishAsync(message, timeout.Token)).IsSuccess; }
        catch (MQTTnet.Exceptions.MqttCommunicationException) { return false; }
        catch (ObjectDisposedException) { return false; }
    }

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        var host = configuration["Mqtt:Host"];
        if (string.IsNullOrWhiteSpace(host))
            return;

        var options = new MqttClientOptionsBuilder()
            .WithTcpServer(host, configuration.GetValue("Mqtt:Port", 1883))
            .WithClientId($"fishnship-web-{Guid.NewGuid():N}")
            .WithProtocolVersion(MqttProtocolVersion.V311)
            .WithCleanSession()
            .WithKeepAlivePeriod(TimeSpan.FromSeconds(20));
        if (configuration["Mqtt:Username"] is { Length: > 0 } username)
            options.WithCredentials(username, configuration["Mqtt:Password"] ?? "");

        var factory = new MqttClientFactory();
        using var client = factory.CreateMqttClient();
        client.ApplicationMessageReceivedAsync += message =>
        {
            var entry = Parse(message.ApplicationMessage);
            if (entry is null)
                return Task.CompletedTask;

            lock (gate)
            {
                if (entry.Kind == "controller")
                    controller = entry;
                events.Enqueue(entry);
                if (events.Count > HistoryLimit)
                    events.Dequeue();
            }

            return Task.CompletedTask;
        };

        var subscriptions = factory.CreateSubscribeOptionsBuilder()
            .WithTopicFilter(OrderTopic)
            .WithTopicFilter(StatusTopic)
            .WithTopicFilter(ControllerTopic)
            .WithTopicFilter(ReplyTopic)
            .WithTopicFilter(PresenceTopic)
            .Build();

        while (!stoppingToken.IsCancellationRequested)
        {
            SetConnection("connecting");
            try
            {
                using var timeout = CancellationTokenSource.CreateLinkedTokenSource(stoppingToken);
                timeout.CancelAfter(TimeSpan.FromSeconds(10));
                var result = await client.ConnectAsync(options.Build(), timeout.Token);
                if (result.ResultCode != MqttClientConnectResultCode.Success)
                    throw new InvalidOperationException($"Connection rejected ({result.ResultCode}).");

                var subscribed = await client.SubscribeAsync(subscriptions, timeout.Token);
                if (subscribed.Items.Count != 5 || subscribed.Items.Any(item => (int)item.ResultCode >= 128))
                    throw new InvalidOperationException("Broker rejected a warehouse subscription.");

                lock (gate)
                {
                    connection = "connected";
                    publisher = client;
                }
                logger.LogInformation("MQTT warehouse subscriptions are active.");
                while (client.IsConnected)
                    await Task.Delay(TimeSpan.FromSeconds(1), stoppingToken);
            }
            catch (Exception ex) when (!stoppingToken.IsCancellationRequested)
            {
                logger.LogWarning("MQTT warehouse listener will retry ({FailureType}).", ex.GetType().Name);
            }
            finally
            {
                SetConnection("disconnected");
                if (client.IsConnected)
                {
                    using var disconnectTimeout = new CancellationTokenSource(TimeSpan.FromSeconds(2));
                    try { await client.DisconnectAsync(factory.CreateClientDisconnectOptionsBuilder().Build(), disconnectTimeout.Token); }
                    catch (Exception ex) { logger.LogDebug("MQTT disconnect ended with {FailureType}.", ex.GetType().Name); }
                }
            }

            await Task.Delay(TimeSpan.FromSeconds(5), stoppingToken);
        }
    }

    private void SetConnection(string value)
    {
        lock (gate)
        {
            connection = value;
            if (value == "disconnected")
            {
                controller = null;
                publisher = null;
            }
        }
    }

    private static WarehouseEvent? Parse(MqttApplicationMessage message)
    {
        if (message.Payload.Length is 0 or > 8192)
            return null;

        var receivedAt = DateTimeOffset.UtcNow;
        if (message.Topic is StatusTopic or ControllerTopic or PresenceTopic)
        {
            var payload = message.ConvertPayloadToString().Trim().ToLowerInvariant();
            if (payload is "online" or "offline")
                return new("controller", null, null, payload, receivedAt, message.Retain);
        }

        if (message.Topic is not (OrderTopic or StatusTopic or ReplyTopic))
            return null;

        try
        {
            using var document = JsonDocument.Parse(message.Payload, new JsonDocumentOptions { MaxDepth = 8 });
            var body = document.RootElement;
            if (message.Topic == ReplyTopic)
                return ParseReply(body, receivedAt);

            if (body.ValueKind != JsonValueKind.Object ||
                !body.TryGetProperty("orderId", out var id) ||
                id.ValueKind != JsonValueKind.Number || !id.TryGetInt32(out var orderId) || orderId <= 0)
                return null;

            if (message.Topic == OrderTopic && body.TryGetProperty("fishId", out var fish) &&
                fish.ValueKind == JsonValueKind.Array)
                return new("order", orderId, fish.GetArrayLength(), "received", receivedAt, message.Retain);

            if (message.Topic == StatusTopic && body.TryGetProperty("status", out var state) &&
                state.ValueKind == JsonValueKind.String)
            {
                var status = state.GetString()?.Trim().ToLowerInvariant();
                if (status is "pending" or "processing" or "completed" or "failed" or "cancelled" or "shipped")
                    return new("status", orderId, null, status, receivedAt, message.Retain);
            }
        }
        catch (JsonException)
        {
            // External MQTT messages may use a different payload format.
        }

        return null;
    }

    private static WarehouseEvent? ParseReply(JsonElement body, DateTimeOffset receivedAt)
    {
        if (body.ValueKind != JsonValueKind.Object ||
            !body.TryGetProperty("id", out var id) || id.ValueKind != JsonValueKind.String ||
            !Guid.TryParseExact(id.GetString(), "N", out _) ||
            !body.TryGetProperty("status", out var state) || state.ValueKind != JsonValueKind.String)
            return null;

        var status = state.GetString();
        return status is "ready" or "busy" or "accepted" or "simulated" or "cancelling" or "cancelled" or "idle"
            ? new("diagnostic", null, null, status, receivedAt, false, id.GetString())
            : null;
    }
}

internal sealed record WarehouseEvent(
    string Kind, int? OrderId, int? FishCount, string Status, DateTimeOffset ReceivedAt, bool Retained, string? CommandId = null);

internal sealed record WarehouseSnapshot(
    string Connection, WarehouseEvent? Controller, WarehouseEvent[] Events);
