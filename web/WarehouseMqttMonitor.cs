using System.Text.Json;
using MQTTnet;
using MQTTnet.Formatter;

internal sealed class WarehouseMqttMonitor(IConfiguration configuration, ILogger<WarehouseMqttMonitor> logger)
    : BackgroundService
{
    private const string OrderTopic = "fishnship/warehouse/order";
    private const string StatusTopic = "fishnship/warehouse/status";
    private const string ControllerTopic = "fishnship/warehouse";
    private const int HistoryLimit = 25;

    private readonly object gate = new();
    private readonly Queue<WarehouseEvent> events = new();
    private string connection = "disabled";
    private WarehouseEvent? controller;

    public WarehouseSnapshot GetSnapshot()
    {
        lock (gate)
            return new(connection, controller, events.Reverse().ToArray());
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
                if (subscribed.Items.Count != 3 || subscribed.Items.Any(item => (int)item.ResultCode >= 128))
                    throw new InvalidOperationException("Broker rejected a warehouse subscription.");

                SetConnection("connected");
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
                controller = null;
        }
    }

    private static WarehouseEvent? Parse(MqttApplicationMessage message)
    {
        if (message.Payload.Length is 0 or > 8192)
            return null;

        var receivedAt = DateTimeOffset.UtcNow;
        if (message.Topic is StatusTopic or ControllerTopic)
        {
            var payload = message.ConvertPayloadToString().Trim().ToLowerInvariant();
            if (payload is "online" or "offline")
                return new("controller", null, null, payload, receivedAt, message.Retain);
        }

        if (message.Topic is not (OrderTopic or StatusTopic))
            return null;

        try
        {
            using var document = JsonDocument.Parse(message.Payload, new JsonDocumentOptions { MaxDepth = 8 });
            var body = document.RootElement;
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
}

internal sealed record WarehouseEvent(
    string Kind, int? OrderId, int? FishCount, string Status, DateTimeOffset ReceivedAt, bool Retained);

internal sealed record WarehouseSnapshot(
    string Connection, WarehouseEvent? Controller, WarehouseEvent[] Events);
