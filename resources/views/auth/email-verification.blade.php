<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verify your email - ORVANTA</title>
</head>
<body>
    <main>
        <h1>Confirm your email address</h1>
        <p>Continue only if you requested an ORVANTA account using this email address.</p>
        <form method="POST" action="{{ url()->full() }}">
            @csrf
            <button type="submit">Confirm email address</button>
        </form>
    </main>
</body>
</html>
