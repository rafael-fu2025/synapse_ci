package com.humus.synapse;

import java.io.IOException;
import java.net.ProtocolException;
import okhttp3.HttpUrl;
import okhttp3.Interceptor;
import okhttp3.Response;

/**
 * Reject LAN API redirects inside OkHttp's follow-up loop, before it can forward
 * Authorization, cookies or a replayable credential-bearing body to another hop.
 * An application interceptor (or RN fetch redirect option) runs too late.
 */
public final class LanApiRedirectInterceptor implements Interceptor {
  static boolean isPrivateIpv4(String host) {
    if (host == null || host.isEmpty()) {
      return false;
    }
    String[] parts = host.split("\\.", -1);
    if (parts.length != 4) {
      return false;
    }
    int[] octets = new int[4];
    for (int index = 0; index < 4; index++) {
      String part = parts[index];
      int length = part.length();
      if (length == 0 || length > 3 || (length > 1 && part.charAt(0) == '0')) {
        return false;
      }
      int value = 0;
      for (int pos = 0; pos < length; pos++) {
        char ch = part.charAt(pos);
        if (ch < '0' || ch > '9') {
          return false;
        }
        value = value * 10 + (ch - '0');
      }
      if (value > 255) {
        return false;
      }
      octets[index] = value;
    }
    return octets[0] == 10
        || (octets[0] == 172 && octets[1] >= 16 && octets[1] <= 31)
        || (octets[0] == 192 && octets[1] == 168);
  }

  static boolean isLanApi(HttpUrl url) {
    return "http".equals(url.scheme()) && isPrivateIpv4(url.host());
  }

  @Override
  public Response intercept(Chain chain) throws IOException {
    HttpUrl requestUrl = chain.request().url();
    Response response = chain.proceed(chain.request());
    // All 3xx, including same-origin and relative redirects, fail closed. The
    // fixed API origin has no legitimate redirect contract; never inspect/log
    // Location or credentials. ProtocolException is not retryable by OkHttp.
    if (isLanApi(requestUrl) && response.code() >= 300 && response.code() < 400) {
      response.close();
      throw new ProtocolException("LAN API redirects are not permitted");
    }
    return response;
  }
}
