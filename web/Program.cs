using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.AspNetCore.RateLimiting;

var builder = WebApplication.CreateBuilder(args);
var hostedOrigin = builder.Configuration["Arduino:HostedOrigin"] ?? "https://fishnship.mercantec.tech";
var warehouseOrigin = builder.Configuration["Mqtt:WebOrigin"] ?? "https://fishnship.mercantec.tech";
var bridgeKey = RandomNumberGenerator.GetHexString(32);
builder.WebHost.ConfigureKestrel(options => options.Limits.MaxRequestBodySize = 1024 * 1024);
builder.Services.AddSingleton<FirmwareWorkspace>();
builder.Services.AddSingleton<WarehouseMqttMonitor>();
builder.Services.AddHostedService(services => services.GetRequiredService<WarehouseMqttMonitor>());
builder.Services.AddRateLimiter(options =>
{
    options.RejectionStatusCode = StatusCodes.Status429TooManyRequests;
    options.AddFixedWindowLimiter("warehouse-events", limiter =>
    {
        limiter.PermitLimit = 15;
        limiter.Window = TimeSpan.FromMinutes(1);
        limiter.QueueLimit = 0;
    });
    options.AddFixedWindowLimiter("warehouse-jog", limiter =>
    {
        limiter.PermitLimit = 60;
        limiter.Window = TimeSpan.FromMinutes(1);
        limiter.QueueLimit = 0;
    });
});
builder.Services.AddCors(options => options.AddPolicy("HostedUpload", policy => policy
    .WithOrigins(hostedOrigin).WithMethods("POST").WithHeaders("Content-Type", "X-FishNShip-Key")));
var app = builder.Build();

app.UseDefaultFiles(new DefaultFilesOptions { RedirectToAppendTrailingSlash = false });
app.UseStaticFiles(new StaticFileOptions
{
    OnPrepareResponse = file => file.Context.Response.Headers.CacheControl = "no-cache",
});
app.UseCors();
app.UseRateLimiter();

app.MapGet("/api/warehouse/mqtt", (HttpContext context, WarehouseMqttMonitor monitor) =>
{
    context.Response.Headers.CacheControl = "no-store";
    return monitor.GetSnapshot();
});

app.MapPost("/api/warehouse/mqtt/events", (HttpContext context, WarehouseEventDraft request, WarehouseMqttMonitor monitor) =>
    IsEventOrigin(context)
        ? PublishWarehouseEvent(request, monitor, context.RequestAborted)
        : Task.FromResult(Results.StatusCode(403)))
    .RequireRateLimiting("warehouse-events");

app.MapPost("/api/warehouse/mqtt/test-order", (HttpContext context, WarehouseMqttMonitor monitor) =>
{
    if (!IsLocalWarehouseSender(context))
        return Task.FromResult(Results.StatusCode(403));

    return PublishMqttMessage(WarehouseMqttMonitor.OrderTopic,
        """{"orderId":900001,"fishId":[4,4,8]}""", monitor, context.RequestAborted);
}).RequireRateLimiting("warehouse-events");

app.MapPost("/api/warehouse/mqtt/publish", (HttpContext context, WarehouseMessageDraft request, WarehouseMqttMonitor monitor) =>
    IsLocalWarehouseSender(context)
        ? PublishWarehouseMessage(request, monitor, context.RequestAborted)
        : Task.FromResult(Results.StatusCode(403)))
    .RequireRateLimiting("warehouse-events");

app.MapPost("/api/warehouse/mqtt/jog", (HttpContext context, WarehouseJogDraft request, WarehouseMqttMonitor monitor) =>
{
    if (!IsLocalWarehouseSender(context))
        return Task.FromResult(Results.StatusCode(403));
    if (request.OrderId <= 0 || request.Output is not { Length: 2 } channel ||
        channel[0] != 'Q' || channel[1] is < '1' or > '8')
        return Task.FromResult(Results.BadRequest(new { message = "A jog needs a positive order ID and an output from Q1 to Q8." }));

    var payload = JsonSerializer.Serialize(new { orderId = request.OrderId, jog = channel });
    return PublishMqttMessage(WarehouseMqttMonitor.OrderTopic, payload, monitor, context.RequestAborted);
}).RequireRateLimiting("warehouse-jog");

var firmware = app.MapGroup("/api/firmware");
firmware.MapGet("/sketch", (FirmwareWorkspace workspace) => Results.Ok(workspace.ReadSketch()));
firmware.MapPost("/sketch", (HttpContext context, SketchEdit edit, FirmwareWorkspace workspace) =>
    IsLocalEditor(context) ? workspace.SaveSketch(edit) : Results.StatusCode(403));
firmware.MapPost("/ports", async (HttpContext context, FirmwareWorkspace workspace) =>
    IsLocalEditor(context) ? await workspace.ListPorts(context.RequestAborted) : Results.StatusCode(403));
firmware.MapPost("/compile", async (HttpContext context, SketchEdit edit, FirmwareWorkspace workspace) =>
{
    if (!IsLocalEditor(context) &&
        !(workspace.AllowsHostedCompile && context.Request.Headers["X-Lager-Editor"] == "1"))
    {
        context.Response.StatusCode = 403;
        return;
    }
    await workspace.Run(context, edit, upload: false);
});
firmware.MapPost("/upload", async (HttpContext context, SketchEdit edit, FirmwareWorkspace workspace) =>
{
    if (!IsLocalEditor(context)) { context.Response.StatusCode = 403; return; }
    await workspace.Run(context, edit, upload: true);
});

firmware.MapPost("/bridge-key", (HttpContext context, FirmwareWorkspace workspace) =>
{
    var origin = context.Request.Headers.Origin.ToString();
    if (!workspace.LocalToolsEnabled || !IsLocalEditor(context) ||
        (origin.Length > 0 && origin != $"{context.Request.Scheme}://{context.Request.Host.Value}"))
        return Results.StatusCode(403);

    context.Response.Headers.CacheControl = "no-store";
    return Results.Ok(new { key = bridgeKey });
});

var bridge = app.MapGroup("/api/usb").RequireCors("HostedUpload");
bridge.MapPost("/ports", async (HttpContext context, FirmwareWorkspace workspace) =>
    IsPaired(context, workspace) ? await workspace.ListPorts(context.RequestAborted) : Results.StatusCode(403));
bridge.MapPost("/compile", async (HttpContext context, SketchEdit edit, FirmwareWorkspace workspace) =>
{
    if (!IsPaired(context, workspace)) { context.Response.StatusCode = 403; return; }
    await workspace.Run(context, edit, upload: false);
});
bridge.MapPost("/upload", async (HttpContext context, SketchEdit edit, FirmwareWorkspace workspace) =>
{
    if (!IsPaired(context, workspace)) { context.Response.StatusCode = 403; return; }
    await workspace.Run(context, edit, upload: true);
});

app.Run(app.Configuration["urls"] ?? "http://localhost:5080");

bool IsEventOrigin(HttpContext context)
{
    var origin = context.Request.Headers.Origin.ToString();
    return origin == warehouseOrigin ||
        origin == $"http://{context.Request.Host.Value}" &&
        (context.Request.Host.Host == "localhost" ||
         IPAddress.TryParse(context.Request.Host.Host.Trim('[', ']'), out var address) && IPAddress.IsLoopback(address));
}

static async Task<IResult> PublishWarehouseEvent(WarehouseEventDraft request, WarehouseMqttMonitor monitor, CancellationToken cancellationToken)
{
    if (!WarehouseMqttMonitor.IsEventName(request.Name))
        return Results.BadRequest(new { message = "Use an event name of 1–48 lowercase letters, digits, dashes or underscores, starting with a letter." });
    if (string.IsNullOrWhiteSpace(request.Payload) || Encoding.UTF8.GetByteCount(request.Payload) > 4096)
        return Results.BadRequest(new { message = "Enter a JSON payload of at most 4 KB." });

    try { using var parsed = JsonDocument.Parse(request.Payload); }
    catch (JsonException) { return Results.BadRequest(new { message = "Enter valid JSON." }); }

    return await PublishMqttMessage(WarehouseMqttMonitor.EventTopicPrefix + request.Name, request.Payload,
        monitor, cancellationToken);
}

static Task<IResult> PublishWarehouseMessage(WarehouseMessageDraft request, WarehouseMqttMonitor monitor, CancellationToken cancellationToken)
{
    if (request.Topic is not (WarehouseMqttMonitor.OrderTopic or WarehouseMqttMonitor.StatusTopic))
        return Task.FromResult(Results.BadRequest(new { message = "Select the warehouse order or status topic." }));
    if (string.IsNullOrWhiteSpace(request.Payload) || Encoding.UTF8.GetByteCount(request.Payload) > 4096)
        return Task.FromResult(Results.BadRequest(new { message = "Enter a JSON payload of at most 4 KB." }));

    try
    {
        using var document = JsonDocument.Parse(request.Payload);
        var body = document.RootElement;
        if (body.ValueKind != JsonValueKind.Object || !body.TryGetProperty("orderId", out var id) || !IsPositiveInt(id))
            return Task.FromResult(Results.BadRequest(new { message = "Enter a positive integer orderId." }));
        if (request.Topic == WarehouseMqttMonitor.OrderTopic &&
            (!body.TryGetProperty("fishId", out var fish) || fish.ValueKind != JsonValueKind.Array ||
             fish.GetArrayLength() is < 1 or > 100 || !fish.EnumerateArray().All(IsPositiveInt)))
            return Task.FromResult(Results.BadRequest(new { message = "An order requires 1–100 positive integer fishId entries." }));
        if (request.Topic == WarehouseMqttMonitor.StatusTopic &&
            (!body.TryGetProperty("status", out var status) || status.ValueKind != JsonValueKind.String ||
             !WarehouseMqttMonitor.IsOrderStatus(status.GetString())))
            return Task.FromResult(Results.BadRequest(new { message = "Use pending, processing, completed, failed, cancelled or shipped as the status." }));
    }
    catch (JsonException)
    {
        return Task.FromResult(Results.BadRequest(new { message = "Enter valid JSON." }));
    }

    return PublishMqttMessage(request.Topic, request.Payload, monitor, cancellationToken);
}

static bool IsPositiveInt(JsonElement value) =>
    value.ValueKind == JsonValueKind.Number && value.TryGetInt32(out var number) && number > 0;

static async Task<IResult> PublishMqttMessage(string topic, string payload, WarehouseMqttMonitor monitor, CancellationToken cancellationToken)
{
    try
    {
        return await monitor.PublishEvent(topic, payload, cancellationToken)
            ? Results.Ok(new { topic })
            : Results.Json(new { message = "The MQTT broker is disconnected or did not accept the event." }, statusCode: 503);
    }
    catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
    {
        return Results.Json(new { message = "The broker did not confirm delivery in time." }, statusCode: 503);
    }
}

bool IsPaired(HttpContext context, FirmwareWorkspace workspace)
{
    var key = context.Request.Headers["X-FishNShip-Key"].ToString();
    return workspace.LocalToolsEnabled && IsLoopback(context) &&
        context.Request.Headers.Origin == hostedOrigin &&
        key.Length == bridgeKey.Length &&
        CryptographicOperations.FixedTimeEquals(Encoding.UTF8.GetBytes(key), Encoding.UTF8.GetBytes(bridgeKey));
}

static bool IsLocalEditor(HttpContext context) =>
    IsLoopback(context) && context.Request.Headers["X-Lager-Editor"] == "1";

static bool IsLocalWarehouseSender(HttpContext context) =>
    IsLoopback(context) && context.Request.Headers.Origin == $"http://{context.Request.Host.Value}";

static bool IsLoopback(HttpContext context) =>
    context.Connection.RemoteIpAddress is { } address && IPAddress.IsLoopback(address) &&
    (string.Equals(context.Request.Host.Host, "localhost", StringComparison.OrdinalIgnoreCase) ||
     IPAddress.TryParse(context.Request.Host.Host.Trim('[', ']'), out var hostAddress) && IPAddress.IsLoopback(hostAddress));

internal sealed record WarehouseEventDraft(string? Name, string? Payload);
internal sealed record WarehouseMessageDraft(string? Topic, string? Payload);
internal sealed record WarehouseJogDraft(int OrderId, string? Output);
