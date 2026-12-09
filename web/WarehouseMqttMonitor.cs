using System.Text.Json;
using System.Text.RegularExpressions;
using MQTTnet;
using MQTTnet.Formatter;
using MQTTnet.Protocol;

internal sealed class WarehouseMqttMonitor(IConfiguration configuration, ILogger<WarehouseMqttMonitor> logger)
    : BackgroundService
{
    public const string OrderTopic = "fishnship/warehouse/order";
    public const string StatusTopic = "fishnship/warehouse/status";
    private const string ControllerTopic = "fishnship/warehouse";
    public const string EventTopicPrefix = "fishnship/events/";
    private const string SimulationStatusTopic = EventTopicPrefix + "order-simulation";
    private const string JogStatusTopic = EventTopicPrefix + "motor-jog";
    private const int HistoryLimit = 25;
    private static readonly Regex EventName = new(@"\A[a-z][a-z0-9_-]{0,47}\z", RegexOptions.CultureInvariant | RegexOptions.NonBacktracking);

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

    public static bool IsEventName(string? name) => name is not null && EventName.IsMatch(name);
    public static bool IsOrderStatus(string? status) =>
        status is "pending" or "processing" or "completed" or "failed" or "cancelled" or "shipped";

    public async Task<bool> PublishEvent(string topic, string payload, CancellationToken cancellationToken)
    {
        IMqttClient? client;
        lock (gate) client = publisher;
        if (client is null || !client.IsConnected)
            return false;

        var message = new MqttApplicationMessageBuilder()
            .WithTopic(topic)
            .WithPayload(payload)
            .WithQualityOfServiceLevel(MqttQualityOfServiceLevel.AtLeastOnce)
            .WithRetainFlag(false)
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
            .WithTopicFilter(EventTopicPrefix + "+")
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
                if (subscribed.Items.Count != 4 || subscribed.Items.Any(item => (int)item.ResultCode >= 128))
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
        var activity = message.Topic is SimulationStatusTopic or JogStatusTopic;
        if (message.Topic.StartsWith(EventTopicPrefix, StringComparison.Ordinal) &&
            IsEventName(message.Topic[EventTopicPrefix.Length..]) && !activity)
            return new("event", null, null, "received", receivedAt, message.Retain, message.Topic);

        if (message.Topic is StatusTopic or ControllerTopic)
        {
            var payload = message.ConvertPayloadToString().Trim().ToLowerInvariant();
            if (payload is "online" or "offline")
                return new("controller", null, null, payload, receivedAt, message.Retain);
        }

        if (message.Topic is not (OrderTopic or StatusTopic) && !activity)
            return null;

        try
        {
            using var document = JsonDocument.Parse(message.Payload, new JsonDocumentOptions { MaxDepth = 8 });
            var body = document.RootElement;
            if (body.ValueKind != JsonValueKind.Object ||
                !body.TryGetProperty("orderId", out var id) ||
                id.ValueKind != JsonValueKind.Number || !id.TryGetInt32(out var orderId) || orderId <= 0)
                return null;

            if (activity)
                return ParseActivity(message, body, orderId, receivedAt);

            if (message.Topic == OrderTopic && body.TryGetProperty("fishId", out var fish) &&
                fish.ValueKind == JsonValueKind.Array)
                return new("order", orderId, fish.GetArrayLength(), "received", receivedAt, message.Retain);

            if (message.Topic == StatusTopic && body.TryGetProperty("status", out var state) &&
                state.ValueKind == JsonValueKind.String)
            {
                var status = state.GetString()?.Trim().ToLowerInvariant();
                if (status is not null && IsOrderStatus(status))
                    return new("status", orderId, null, status, receivedAt, message.Retain);
            }
        }
        catch (JsonException)
        {
            // External MQTT messages may use a different payload format.
        }

        return null;
    }

    private static WarehouseEvent? ParseActivity(MqttApplicationMessage message, JsonElement body, int orderId, DateTimeOffset receivedAt)
    {
        if (!body.TryGetProperty("status", out var state) || state.ValueKind != JsonValueKind.String)
            return null;

        var status = state.GetString();
        if (message.Topic == SimulationStatusTopic &&
            status is "processing" or "simulated" or "cancelled" or "interrupted" &&
            body.TryGetProperty("fishCount", out var count) &&
            count.ValueKind == JsonValueKind.Number && count.TryGetInt32(out var fishCount) && fishCount is >= 1 and <= 100)
            return new("simulation", orderId, fishCount, status, receivedAt, message.Retain, message.Topic);

        if (message.Topic == JogStatusTopic && status is "accepted" or "completed" or "cancelled" &&
            body.TryGetProperty("output", out var output) && output.ValueKind == JsonValueKind.String &&
            output.GetString() is { Length: 2 } channel && channel[0] == 'Q' && channel[1] is >= '1' and <= '8')
            return new("jog", orderId, null, status, receivedAt, message.Retain, message.Topic, channel);

        return null;
    }
}

internal sealed record WarehouseEvent(
    string Kind, int? OrderId, int? FishCount, string Status, DateTimeOffset ReceivedAt, bool Retained, string? Topic = null, string? Output = null);

internal sealed record WarehouseSnapshot(
    string Connection, WarehouseEvent? Controller, WarehouseEvent[] Events);
